<?php
/* WP Toolkit > Install Wordpress (the 2087 modal): core's wordpress_install(),
   the same as the account panel's Install WordPress - everything in the home
   folder as the account, a database of its own. Here: the top of a site (an
   account's main domain or one of its addon domains / subdomains), English. */
$domain         = strtolower(trim((string)($_POST['domain'] ?? '')));
$title          = trim((string)($_POST['title'] ?? ''));
$admin_user     = trim((string)($_POST['user'] ?? ''));
$admin_password = (string)($_POST['password'] ?? '');
$admin_email    = trim((string)($_POST['email'] ?? ''));

/* the account's main domain or one of its addon domains / subdomains */
$user = wp_domain_account($db, $ini, $domain);

if ($user === '') {
	$errmsg = 'Error: there is no site '.h($domain).' on this server.';
} else {
	$r = wordpress_install($user, array('domain' => $domain, 'path' => '', 'title' => $title, 'admin_user' => $admin_user,
	                                    'admin_password' => $admin_password, 'admin_email' => $admin_email, 'locale' => 'en_US'));
	if ($r['ok'])
		$successmsg = $r['message'].($r['warnings'] ? ' '.implode(' ', $r['warnings']) : '');
	else
		$errmsg = 'Error: '.$r['error'];
}
