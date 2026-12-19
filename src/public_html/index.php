<?php
  	if(in_array('shell_exec', explode(',', ini_get('disable_functions'))) || !function_exists('shell_exec')) {
		echo "<pre style=\"border:1px solid #FCC;background:#FEE;color:#D55;padding:20px;max-width:300px;text-align:center;margin:20% auto;\"><b>Error:</b> Reqad requires shell_exec function.</pre>";
		exit;
	}

    include('defines.php');
    $db->busyTimeout(5000);   // wait for another writer (a transfer, cron) instead of failing at once
    include('modules/functions.php');
    // Account / database / email operations, shared with bin/reqad (and the API).
    foreach (glob(_PATH.'/app/functions/*.php') as $app_functions_file)
        require_once($app_functions_file);
    // Web login (sessions, 2FA, brute-force protection). See app/auth/auth.php.
    require_once(_PATH.'/app/auth/auth.php');
    // REST API tokens and endpoint table (served by app/api/index.php, not here).
    require_once(_PATH.'/app/api/api.php');
    require_once(_PATH.'/app/api/routes.php');
    // AI assistants over MCP (Settings > AI access; the server is `reqad mcp serve`).
    require_once(_PATH.'/app/mcp/mcp.php');

    // Render every date() in the panel in the server's own timezone. php.ini
    // often has no date.timezone (PHP then assumes UTC), which made scheduled
    // times display in a different zone than the one systemd acted on.
    date_default_timezone_set(system_timezone());

    // Discover add-on modules (public_html/plugins/*/plugin.php). Must run before
    // ajax.php so plugin ajax handlers are registered when its dispatch tail runs.
    plugins_load();

    // Web-login mode: serve /login/, handle /logout/, and refuse anything
    // without an active session (nginx's auth_request already did the same
    // for the request as a whole; this covers PHP). No-op on basic auth.
    auth_gate();

    // CSRF: every state change goes over POST, so a single guard here protects
    // both form submits and AJAX (which posts to ajax.php, included next). GET
    // stays read-only and needs no token. See templates/footer.php for the
    // client that supplies the token.
    if($_SERVER['REQUEST_METHOD'] === 'POST')
        csrf_check();

    // Compute the token now, while $db is guaranteed to be the SQLite handle.
    // Some page templates reuse the global $db as a loop variable (e.g. the
    // databases page), so csrf_secret() must not first run during footer render
    // or it would fatal on a clobbered $db and blank out window.CSRF site-wide.
    $csrf_token = csrf_token();

    include('modules/ajax.php');

    $req = $_SERVER['REQUEST_URI']; 
    if($req == '/index.php') {
        header("Location: ".$_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST']);
        exit;
    }
    #echo '<pre>'; var_dump($req);
    // Split on the PATH only — REQUEST_URI includes the query string, which would
    // otherwise leak into the last path segment (e.g. /account/john?tab=config
    // would make $reqs[2] = 'john?tab=config' -> wrong account).
    $reqs = explode('/', parse_url($req, PHP_URL_PATH));
    #echo '<pre>'; var_dump($reqs);
    $route = $reqs[1];

	$allowed_actions = array(
		'accounts'			=> array('create-account', 'edit-account', 'delete-account'),
		'addon-domains'		=> array('add-addon-domain', 'edit-addon-domain', 'delete-addon-domain', 'addon-domain-mail', 'addon-domain-redirect'),
		'account'			=> array('alias-add', 'alias-delete', 'reissue-ssl', 'config-save', 'config-restore', 'account-limits', 'pool-pm', 'account-db-limit'),
		'databases' 		=> array('create-database', 'delete-database', 'change-db-password', 'assign-database'),
		'email-accounts' 	=> array('create-email', 'edit-email', 'delete-email'),
		'email'				=> array('clamav-exim'),
		'email-config'		=> array('save-mail-settings', 'save-mail-rbl', 'save-mail-dbl', 'save-mail-skiprbl', 'reset-mail-limit', 'mail-hold-release', 'mail-hold-frozen'),
		'forwarders'		=> array('create-forwarder', 'edit-forwarder', 'delete-forwarder'),
		'autoresponders'	=> array('create-autoresponder', 'edit-autoresponder', 'delete-autoresponder'),
		'email-filters'		=> array('create-email-filter', 'edit-email-filter', 'delete-email-filter', 'save-email-filter-raw'),
		'spam-filters'		=> array('create-spam-rule', 'delete-spam-rule', 'save-spam-rules'),
		'ssl'				=> array('update-ssl'),
		'settings'			=> array('settings', 'settings-smtp', 'auto-update-cron', 'settings-limits'),
		'security'			=> array('security-password', 'security-2fa-start', 'security-2fa-enable',
							       'security-2fa-disable', 'security-2fa-codes', 'security-session-revoke',
							       'security-sessions-revoke-all', 'security-unban', 'security-fw', 'security-device-forget', 'security-email', 'security-passkey', 'security-shell-default', 'security-shell-log'),
		'deployments'		=> array('deploy-site-save', 'deploy-site-remove'),
		'bandwidth'			=> array('stats-settings', 'stats-geoip-update'),
		'resources'			=> array('resources-stop'),
		'api-access'		=> array('api-access-toggle', 'api-access-token-create', 'api-access-token-revoke'),
		'ai-access'			=> array('ai-access-toggle', 'ai-access-token-create', 'ai-access-token-revoke'),
		'dns-settings'		=> array('dns-settings'),
		'dns-cluster'		=> array('dns-cluster-add', 'dns-cluster-remove', 'dns-cluster-sync', 'dns-cluster-drop-kept'),
		'dns-keys'			=> array('dns-keys-toggle', 'dns-key-create', 'dns-key-revoke', 'dns-key-zones-add',
							       'dns-key-zone-release', 'dns-key-zones-move', 'dns-key-limit'),
		'php-settings'		=> array('php-settings'),
		'wp-toolkit'		=> array('wp-install', 'wp-clone', 'wp-auto-login'),
		'reboot'			=> array('reboot-server'),
		'backup'			=> array('remote-backup-settings', 'remote-backup-cron', 'remote-backup-restore',
							       'remote-backup-restore-server', 'backup-exclude'),
		'ssh-keys'			=> array('add-ssh-key', 'delete-ssh-key'),
		'cron'				=> array('create-cron', 'edit-cron', 'delete-cron'),
	);

   	$myaction = '';
   	// Actions mutate state, so they are accepted over POST only (and are CSRF
   	// checked above). GET can no longer trigger an action.
   	if(isset($_POST["action"]))
		$myaction 				= $_POST["action"];
	
	$myaction_is_allowed 	= false;

	#echo '<pre>#'.$route.'# -> '.$myaction.' -> '.($myaction_is_allowed===true?'true':'false'); exit;

	if($myaction!='') {
		foreach($allowed_actions as $rt => $actions) {
			if(in_array($myaction, $actions)) {
				$route = $rt;
				$myaction_is_allowed = true;
				break;
			}
		}

		// Fall back to plugin-owned actions (e.g. wg-add-peer).
		if(!$myaction_is_allowed && ($pl = plugin_for_action($myaction))) {
			$route = $pl['route'];
			$myaction_is_allowed = true;
		}

		#echo '<pre>#'.$route.'# -> '.$myaction.' -> '.($myaction_is_allowed===true?'true':'false'); exit;

		// Block disabled-feature actions before they execute any side effect
		if($myaction_is_allowed) {
			$blocked_feature = route_blocked_feature($ini, $route);
			if($blocked_feature !== null) {
				http_response_code(403);
				include('templates/feature-disabled.php');
				exit;
			}
		}

		if($myaction_is_allowed) {
			// A plugin route runs its own action handler; core routes use
			// modules/<action>.php (dashes -> underscores).
			if(($pl = plugin_for_route($route)) && !empty($pl['action_handler']))
				include_once($pl['action_handler']);
			elseif(is_file('modules/'.str_replace('-', '_', $myaction).'.php'))
				include_once('modules/'.str_replace('-', '_', $myaction).'.php');
		}
    }

    $user = clean(auth_user());
    
    error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." ".$route."\n", 3, '../log/route_log');

    // Block direct access to disabled-feature sections
    $blocked_feature = route_blocked_feature($ini, $route);
    if($blocked_feature !== null) {
        http_response_code(403);
        include('templates/feature-disabled.php');
        exit;
    }

    $page_wide = true;   // the table has many columns: use more of a big screen

    switch ($route) {
        case 'accounts':
            $page = isset($_GET["page"])?(int)($_GET["page"]):0;
            include('templates/accounts.php');
            break;
        case 'account':
            // Per-account management page: /account/<user>
            $acct_user = isset($reqs[2]) ? preg_replace('/[^a-z0-9]/', '', $reqs[2]) : '';
            include('templates/account.php');
            break;
        case 'addon-domains':
            include('templates/addon-domains.php');
            break;
        case 'bandwidth':
            include('templates/bandwidth.php');
            break;
        case 'resources':
            include('templates/resources.php');
            break;
        case 'app-installer':
            // App Installer: every account's apps, the switch and the apps offered
            include('templates/app-installer.php');
            break;
        case 'shell-activity':
            // Accounts & Domains > Shell Activity: /shell-activity/[<user>/]
            include('templates/shell-activity.php');
            break;
        case 'ssh-keys':
            include('templates/ssh-keys.php');
            break;
        case 'databases':
            include('templates/databases.php');
            break;
        case 'mysqltuner':
            include('templates/mysqltuner.php');
            break;
        case 'ssl':
            include('templates/ssl.php');
            break;
        case 'dns':
            include('templates/dns.php');
            break;
        case 'cron':
            include('templates/cron.php');
            break;
		case 'services':
            include('templates/services.php');
            break;
		case 'processes':
            include('templates/processes.php');
            break;
		case 'apache':
            include('templates/apache.php');
            break;
		case 'backup':
            include('templates/backup.php');
            break;
		case 'transfer-tool':
            include('templates/transfer-tool.php');
            break;
		case 'backupdb':
            include('templates/backupdb.php');
            break;
        case 'email-accounts':
            #$page = isset($_GET["page"])?(int)($_GET["page"]):0;
            include('templates/email-accounts.php');
            break;
		case 'forwarders':
			include('templates/forwarders.php');
			break;
		case 'autoresponders':
			include('templates/autoresponders.php');
			break;
		case 'email-filters':
			include('templates/email-filters.php');
			break;
		case 'spam-filters':
			include('templates/spam-filters.php');
			break;
		case 'mailing-lists':
			include('templates/mailing-lists.php');
			break;
        case 'check-email-settings':
            include('templates/check-email-settings.php');
            break;
        case 'email':
            include('templates/email.php');
            break;

        case 'email-config':
            include('templates/email-config.php');
            break;

        case 'email-stats':
            include('templates/email-stats.php');
            break;
        case 'settings':
            include('templates/settings.php');
            break;
        case 'security':
            include('templates/security.php');
            break;
        case 'api-access':
            include('templates/api-access.php');
            break;
        case 'ai-access':
            include('templates/ai-access.php');
            break;
        case 'deployments':
            include('templates/deployments.php');
            break;
        case 'apps':        // merged into Deployments
            header('Location: /deployments/', true, 301);
            exit;
        case 'dns-settings':
            include('templates/dns-settings.php');
            break;
        case 'dns-keys':        // tabs of DNS Settings now
        case 'dns-cluster':
            // an action that draws the page itself (a new API key, shown once)
            if($_SERVER['REQUEST_METHOD'] === 'POST') {
                $dns_tab = $route === 'dns-keys' ? 'keys' : 'cluster';
                include('templates/dns-settings.php');
                break;
            }
            header('Location: /dns-settings/'.($route === 'dns-keys' ? 'keys' : 'cluster').'/', true, 301);
            exit;
        case 'php-settings':
            include('templates/php-settings.php');
            break;
        case 'wp-toolkit':
            // Per-site page: /wp-toolkit/<id>/ (and /wp-toolkit/<id>/screenshot); /wp-toolkit/<user>/ = its main site
            $wp_user = isset($reqs[2]) ? preg_replace('/[^a-z0-9]/', '', $reqs[2]) : '';
            if($wp_user != '')
                include('templates/wp-site.php');
            else
                include('templates/wp-toolkit.php');
            break;
        case 'terminal':
            include('templates/terminal.php');
            break;
		case 'reboot':
            include('templates/reboot.php');
            break;
		case 'cancel-reboot':
			include('templates/dashboard.php');
            break;
		case 'ping':
            echo "OK";
            break;
		default:
			// Plugin-owned route (feature gating already enforced above).
			if(($pl = plugin_for_route($route))) {
				include($pl['template']);
				break;
			}
			if($route != '') {
				header("Location: ".$_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST']);
				exit;
			}
			$route = 'dashboard';
			include('templates/dashboard.php');
	}
