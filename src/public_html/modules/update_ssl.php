<?php
$domain   	 = trim($_POST["domain"]);
$ssltype   	 = trim($_POST["ssltype"]);
$newcert   	 = trim($_POST["newcert"]);
$privkey   	 = trim($_POST["privkey"]);

$errmsg 	= '';
$successmsg = '';

#sleep(5);
#echo '<pre>'; print_r($_POST); exit;

if(valid_domain($domain)) {
    /* Accounts, addon domains and the hostname alike -- the accounts table alone
       rejected an addon domain (no row) and this server's own hostname. */
    if (ssl_domain_exists($db, $ini, $domain)) {
		$le_owner = $ssltype == 'letsencrypt' ? scope_domain_owner($domain) : '';
		if($le_owner !== '' && ($le_off = ssl_free_error($le_owner)) !== '') {
			$errmsg = 'Error: '.$le_off.' Install a bought certificate for '.$domain.' instead.';
		} else if($ssltype == 'letsencrypt') {
			#shell_exec('sudo certbot --non-interactive --nginx -d '.$domain.',www.'.$domain.' >> '.__DIR__.'/../../log/debug_log 2>&1');

			/* the front server answers the challenge and holds the certificate */
			shell_exec('sudo certbot --non-interactive --'.web_server(web_front($ini))['certbot'].' -d '.escapeshellarg($domain).' >> '.__DIR__.'/../../log/debug_log 2>&1');
			le_ssl_vhost_merge($domain);
			shell_exec('sudo /usr/local/reqad/scripts/update_email_sni >> '.__DIR__.'/../../log/debug_log 2>&1 &');
		} else if($ssltype == 'own' && $newcert != '' && $privkey != '') {
			$r = ssl_custom_site_install($domain, $newcert, $privkey);
			if(!$r['ok'])
				$errmsg = 'Error: '.$r['error'];
			else
				$successmsg = trim($r['message'].' '.implode(' ', $r['warnings']));
		} else {
			$errmsg = "Error: Please check the form for errors, not all fields are filled in.";
		}
	} else {
        $errmsg = "Error: Domain name does not exists on this server.";
    }
} else {
    $errmsg =  "Error: Domain name is wrong, please check what you typed.";
}
//    	error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user().'INSERT INTO accounts VALUES ('.$uid.', "'.$user.'", "'.$domain.'", 0, '.$disk_quota.', '.($has_email?'true':'false').', active, datetime("now"))'."\n", 3, '../log/route_log');

if($errmsg == '' && $successmsg == '') {
	$successmsg =  "Certificate successfully installed.";
//    header("Location: ".$_SERVER['REQUEST_SCHEME'].'://'.$_SERVER['HTTP_HOST'].'/accounts/');
//    exit;
}
?>
