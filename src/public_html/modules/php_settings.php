<?php
$errmsg 	= '';
$successmsg = '';

#echo '<pre>'; print_r($_POST); exit;

$php_ini_allowed = array(
	'allow_url_fopen' => 'boolean',
	'allow_url_include' => 'boolean',
//		'asp_tags',
	'date.timezone' => '',
	'disable_functions' => '',
	'mail.force_extra_parameters' => '',
	'display_errors' => 'boolean',
	'enable_dl' => 'boolean',
	'error_reporting' => '',
	'file_uploads' => 'boolean',
	'log_errors' => 'boolean',
	'max_execution_time' => 'numeric',
	'max_input_time' => 'numeric',
	'max_input_vars' => 'numeric',
	'memory_limit' => 'numeric',
	'max_memory_limit' => 'numeric',
	'output_buffering' => 'numeric',
	'post_max_size' => 'numeric',
	'realpath_cache_size' => 'numeric',
	'realpath_cache_ttl' => 'numeric',
	'session.gc_maxlifetime' => 'numeric',
//	'session.save_path' => '',
	'short_open_tag' => 'boolean',
	'upload_max_filesize' => 'numeric',
	'expose_php' => 'boolean',
	'zlib.output_compression' => 'boolean',
	'pcre.jit' => 'flag01'
);
// PHP's own default for each 'flag01' key (used when php.ini has no active line)
$php_ini_flag_defaults = array('pcre.jit' => 1);

$php_versions = array_map('trim', explode(',', $ini['php_versions']));
if(!isset($_POST['phpver']) || !in_array($_POST['phpver'], $php_versions)) {
	$errmsg = 'Wrong PHP version or no version was received';
}
if($errmsg == '') {
	$phpini_path = array();
	$opcache_path = array();
	$apcu_path = array();
	if(isset($_POST["save_to_all"]) && $_POST["save_to_all"]=='on') {
		foreach($php_versions as $phpver) {
			if($phpver == $ini['php']) {
				$phpini_path[] = '/etc/php.ini';
				$opcache_path[] = '/etc/php.d/10-opcache.ini';
				$apcu_path[] = '/etc/php.d/40-apcu.ini';
			} else {
				$phpini_path []= '/etc/opt/remi/php'.str_replace('.', '', $phpver).'/php.ini';
				$opcache_path[] = '/etc/opt/remi/php'.str_replace('.', '', $phpver).'/php.d/10-opcache.ini';
				$apcu_path[] = '/etc/opt/remi/php'.str_replace('.', '', $phpver).'/php.d/40-apcu.ini';
			}
		}
		$phpver = $_POST['phpver'];
	} else {
		$phpver = $_POST['phpver'];
		if($phpver == $ini['php']) {
			$phpini_path[] = '/etc/php.ini';
			$opcache_path[] = '/etc/php.d/10-opcache.ini';
			$apcu_path[] = '/etc/php.d/40-apcu.ini';
		} else {
			$phpini_path[] = '/etc/opt/remi/php'.str_replace('.', '', $phpver).'/php.ini';
			$opcache_path[] = '/etc/opt/remi/php'.str_replace('.', '', $phpver).'/php.d/10-opcache.ini';
			$apcu_path[] = '/etc/opt/remi/php'.str_replace('.', '', $phpver).'/php.d/40-apcu.ini';
		}
	}

	foreach($phpini_path as $phpini_path_cur) {
		if(!is_file($phpini_path_cur)) {
			$errmsg = 'Cannot find php.ini file '.$phpini_path_cur;
			continue;
		}
	}

	/* PHP-FPM reads these files only when it starts or reloads, so note what
	   they hold now and reload the versions whose files changed (end of file). */
	$fpm_versions = (isset($_POST["save_to_all"]) && $_POST["save_to_all"]=='on') ? $php_versions : array($phpver);
	$ini_sums_before = array();
	foreach(array_merge($phpini_path, $opcache_path, $apcu_path) as $f)
		$ini_sums_before[$f] = trim((string)shell_exec('md5sum '.escapeshellarg($f).' 2>/dev/null'));

	if($errmsg == '') {

		foreach($phpini_path as $phpini_path_cur) {
			unset($php_ini);
			$php_ini = array();

			$output = shell_exec("cat $phpini_path_cur | grep -ve '^;' | grep -ve '^\[' | grep -ve '^\$'");
			$output = array_map('trim', explode("\n", trim($output)));
			foreach($output as $line) {
				$parsed_line = array_map('trim', explode("=", trim($line)));
				#echo "<pre>"; print_r($parsed_line);exit;
				$var = $parsed_line[0];
				$val = $parsed_line[1];
				if(array_key_exists($var, $php_ini_allowed)) {
					$php_ini[$var] = $val;
					error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." $phpini_path_cur $var -> $val\n", 3, '../log/debug_log');
				}
			}
	#		ksort($php_ini);
	#		echo "<pre>"; print_r($php_ini); #exit;

			foreach($php_ini_allowed as $var => $type) {
				$var2 = str_replace('.', '_', $var);
				if($type=='flag01') {
					// 1/0 switch: its own reader/writer (the code below expects On/Off
					// and "key =" with a space, and would append a blank line)
					if(php_ini_flag_set($phpini_path_cur, $var, isset($_POST[$var2]) && $_POST[$var2]=='on', $php_ini_flag_defaults[$var]))
						$successmsg = "PHP Settings saved.";
					continue;
				}
				if(!isset($php_ini[$var])) {
					// search for commented setting
					$output = trim(shell_exec("grep -e '^;$var' $phpini_path_cur | tail -n 1"));
					if($output=='') {
						// if not found, append settings
						shell_exec("echo '$var =' | sudo tee --append $phpini_path_cur");
						$php_ini[$var] = '';
					} else {
						// if found, uncomment setting and parse it
						error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." sudo sed -i 's/^;$var =/$var =/' $phpini_path_cur\n", 3, '../log/debug_log');
						shell_exec("sudo sed -i 's/^;$var =/$var =/' $phpini_path_cur");
						$parsed_line = array_map('trim', explode("=", trim($output)));
						$val = $parsed_line[1];
						$php_ini[$var] = $val;
						error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." $phpini_path_cur $var -> $val\n", 3, '../log/debug_log');
					}
				}
				if($type=='boolean') {
					if(isset($_POST[$var2]) && $_POST[$var2]=='on' && $php_ini[$var] == 'Off') {
	#					$php_ini[$var] == 'On';
						shell_exec("sudo sed -i 's/^$var = Off.*/$var = On/' $phpini_path_cur");
						$successmsg =  "PHP Settings saved.";
					} else if(!isset($_POST[$var2]) && $php_ini[$var] == 'On') {
	#					$php_ini[$var] == 'On';
						shell_exec("sudo sed -i 's/^$var = On.*/$var = Off/' $phpini_path_cur");
						$successmsg =  "PHP Settings saved.";
					}
				} else if($php_ini[$var]!=($_POST[$var2] ?? '')) {
					// never write a blank numeric value — php reads "var =" as 0
					if($type=='numeric' && (!isset($_POST[$var2]) || trim($_POST[$var2])===''))
						continue;
					/* SECURITY: this value used to be pasted into the sed script with
					   only & and / escaped -- those are sed's specials, not the
					   shell's -- so a single quote in it closed the script and the
					   rest ran as a shell command under the panel user's
					   NOPASSWD:ALL sudo. It is now rejected unless it matches what
					   the setting can legitimately hold, escaped for sed, and the
					   whole expression is escapeshellarg()d so nothing in a value
					   can reach the shell as syntax. */
					$newval = (string)$_POST[$var2];
					if(!php_ini_valid_value($type, $newval)) {
						$errmsg = 'Invalid value for '.$var.'.';
						continue;
					}
					error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." $phpini_path_cur $var = $newval\n", 3, '../log/debug_log');
					/* Match on the KEY, not on the current value. The old pattern
					   interpolated the existing value into the regex unescaped, so
					   any setting already holding a slash (date.timezone =
					   Europe/Bucharest) built a broken sed expression and silently
					   never saved. */
					$expr = 's/^'.sed_escape_pattern($var).'[[:space:]]*=.*/'
					      . sed_escape_replacement($var.' = '.$newval).'/';
					shell_exec('sudo sed -i '.escapeshellarg($expr).' '.escapeshellarg($phpini_path_cur));
					$successmsg =  "PHP Settings saved.";
				}
			}
		}
	}
}

// ---- OPcache settings (separate ini: 10-opcache.ini, key=value, 1/0 booleans) ----
if($errmsg == '') {
	$opcache_allowed = array(
		'opcache.enable' => 'boolean',
		'opcache.enable_cli' => 'boolean',
		'opcache.memory_consumption' => 'numeric',
		'opcache.interned_strings_buffer' => 'numeric',
		'opcache.max_accelerated_files' => 'numeric',
	);
	/* Fallbacks used when a key is missing from 10-opcache.ini. A key must never
	   be appended blank: PHP reads an empty value as 0, and
	   opcache.memory_consumption=0 is clamped to 8MB, which no longer fits the
	   interned strings buffer -- PHP then aborts at startup and every CLI run and
	   php-fpm worker for that version dies. */
	$opcache_default = array(
		'opcache.enable' => '1',
		'opcache.enable_cli' => '1',
		'opcache.memory_consumption' => '128',
		'opcache.interned_strings_buffer' => '8',
		'opcache.max_accelerated_files' => '10000',
	);
	foreach($opcache_path as $opcache_path_cur) {
		if(!is_file($opcache_path_cur))
			continue;
		$oc = array();
		$output = shell_exec("cat $opcache_path_cur | grep -ve '^;' | grep -ve '^\[' | grep -ve '^\$'");
		$output = array_map('trim', explode("\n", trim($output)));
		foreach($output as $line) {
			$parsed_line = array_map('trim', explode("=", trim($line), 2));
			$var = $parsed_line[0];
			$val = isset($parsed_line[1]) ? $parsed_line[1] : '';
			if(array_key_exists($var, $opcache_allowed))
				$oc[$var] = $val;
		}
		/* The interned strings buffer is carved out of the same shared segment as
		   opcache.memory_consumption, so it has to fit inside it with room to
		   spare. Writing interned_strings_buffer >= memory_consumption makes PHP
		   abort at startup ("Insufficient shared memory for interned strings
		   buffer"), taking php-fpm and every CLI tool (wp-cli, composer) with it,
		   and the panel can no longer be used to undo it. Validate the pair --
		   posted value where given, current file value otherwise -- and skip the
		   file rather than write a config that kills PHP. */
		$oc_mc  = isset($_POST['opcache_memory_consumption']) && trim($_POST['opcache_memory_consumption']) !== ''
		        ? (int)$_POST['opcache_memory_consumption']
		        : (int)(isset($oc['opcache.memory_consumption']) ? $oc['opcache.memory_consumption'] : $opcache_default['opcache.memory_consumption']);
		$oc_isb = isset($_POST['opcache_interned_strings_buffer']) && trim($_POST['opcache_interned_strings_buffer']) !== ''
		        ? (int)$_POST['opcache_interned_strings_buffer']
		        : (int)(isset($oc['opcache.interned_strings_buffer']) ? $oc['opcache.interned_strings_buffer'] : $opcache_default['opcache.interned_strings_buffer']);
		if($oc_mc < 8)
			$oc_mc = 8;
		if($oc_isb >= $oc_mc) {
			$errmsg = 'OPcache: interned_strings_buffer ('.$oc_isb.'MB) must be smaller than memory_consumption ('.$oc_mc.'MB) '
			        . '-- PHP would refuse to start. Nothing was written to '.$opcache_path_cur.'.';
			continue;
		}

		foreach($opcache_allowed as $var => $type) {
			$var2 = str_replace('.', '_', $var);
			if(!isset($oc[$var])) {
				// search for a commented setting to uncomment, else append
				$commented = trim(shell_exec("grep -e '^;$var=' $opcache_path_cur | tail -n 1"));
				if($commented == '') {
					// append with a working default, never blank (see $opcache_default)
					$def = $opcache_default[$var];
					shell_exec("echo '$var=$def' | sudo tee --append $opcache_path_cur");
					$oc[$var] = $def;
				} else {
					shell_exec("sudo sed -i 's/^;$var=/$var=/' $opcache_path_cur");
					$parsed_line = array_map('trim', explode("=", trim($commented), 2));
					$oc[$var] = isset($parsed_line[1]) ? $parsed_line[1] : '';
				}
			}
			if($type=='boolean') {
				$want = (isset($_POST[$var2]) && $_POST[$var2]=='on') ? '1' : '0';
				if($oc[$var] !== $want) {
					shell_exec("sudo sed -i 's/^$var=.*/$var=$want/' $opcache_path_cur");
					$successmsg = "PHP Settings saved.";
				}
			} else if(isset($_POST[$var2]) && $oc[$var] != $_POST[$var2]) {
				// never write a blank numeric value — it would be read as 0
				if($type=='numeric' && trim($_POST[$var2])==='')
					continue;
				/* SECURITY: this value used to be pasted into the sed script with
				   only & and / escaped -- those are sed's specials, not the
				   shell's -- so a single quote in it closed the script and the
				   rest ran as a shell command under the panel user's
				   NOPASSWD:ALL sudo. It is now rejected unless it matches what
				   the setting can legitimately hold, escaped for sed, and the
				   whole expression is escapeshellarg()d so nothing in a value
				   can reach the shell as syntax. */
				$newval = (string)$_POST[$var2];
				if(!php_ini_valid_value($type, $newval)) {
					$errmsg = 'Invalid value for '.$var.'.';
					continue;
				}
				$expr = 's/^'.sed_escape_pattern($var).'[[:space:]]*=.*/'
				      . sed_escape_replacement($var.'='.$newval).'/';
				shell_exec('sudo sed -i '.escapeshellarg($expr).' '.escapeshellarg($opcache_path_cur));
				$successmsg = "PHP Settings saved.";
			}
		}
	}
}

// ---- APCu settings (separate ini: 40-apcu.ini, key=value, 1/0 booleans) ----
// Only processed when the form actually rendered the APCu controls (apcu_present),
// so saving from a version without APCu can't blank other versions' apcu.ini.
if($errmsg == '' && isset($_POST['apcu_present'])) {
	$apcu_allowed = array(
		'apc.enabled'    => 'boolean',
		'apc.enable_cli' => 'boolean',
		'apc.shm_size'   => 'numeric',
		'apc.serializer' => '',
	);
	foreach($apcu_path as $apcu_path_cur) {
		if(!is_file($apcu_path_cur))
			continue;
		$ac = array();
		$output = shell_exec("cat $apcu_path_cur | grep -ve '^;' | grep -ve '^\[' | grep -ve '^\$'");
		$output = array_map('trim', explode("\n", trim($output)));
		foreach($output as $line) {
			$parsed_line = array_map('trim', explode("=", trim($line), 2));
			$var = $parsed_line[0];
			$val = isset($parsed_line[1]) ? trim($parsed_line[1], "'\"") : '';
			if(array_key_exists($var, $apcu_allowed))
				$ac[$var] = $val;
		}
		foreach($apcu_allowed as $var => $type) {
			$var2 = str_replace('.', '_', $var);
			if(!isset($ac[$var])) {
				$commented = trim(shell_exec("grep -e '^;$var=' $apcu_path_cur | tail -n 1"));
				if($commented == '') {
					shell_exec("echo '$var=' | sudo tee --append $apcu_path_cur");
					$ac[$var] = '';
				} else {
					shell_exec("sudo sed -i 's/^;$var=/$var=/' $apcu_path_cur");
					$parsed_line = array_map('trim', explode("=", trim($commented), 2));
					$ac[$var] = isset($parsed_line[1]) ? trim($parsed_line[1], "'\"") : '';
				}
			}
			if($type=='boolean') {
				$want = (isset($_POST[$var2]) && $_POST[$var2]=='on') ? '1' : '0';
				if($ac[$var] !== $want) {
					shell_exec("sudo sed -i 's/^$var=.*/$var=$want/' $apcu_path_cur");
					$successmsg = "PHP Settings saved.";
				}
			} else if(isset($_POST[$var2])) {
				// strip quotes so single-quoted defaults (e.g. apc.serializer='php') don't break sed
				$newval = str_replace(array("'", '"'), '', $_POST[$var2]);
				// never write a blank numeric value — it would be read as 0
				if($type=='numeric' && trim($newval)==='')
					continue;
				if($ac[$var] != $newval) {
					/* SECURITY: see the php.ini block above — the value is now
					   whitelisted and the sed expression escapeshellarg()d.
					   (Stripping quotes just above already blocked the quote-escape
					   here, but this leaves no half-safe copy of the pattern.) */
					if(!php_ini_valid_value($type, $newval)) {
						$errmsg = 'Invalid value for '.$var.'.';
						continue;
					}
					$expr = 's/^'.sed_escape_pattern($var).'[[:space:]]*=.*/'
					      . sed_escape_replacement($var.'='.$newval).'/';
					shell_exec('sudo sed -i '.escapeshellarg($expr).' '.escapeshellarg($apcu_path_cur));
					$successmsg = "PHP Settings saved.";
				}
			}
		}
	}
}

// ---- reload PHP-FPM of the versions whose ini files changed ----
if(isset($ini_sums_before)) {
	$reloaded = array();
	$reload_failed = array();
	foreach($fpm_versions as $v) {
		$dir = ($v == $ini['php']) ? '/etc' : '/etc/opt/remi/php'.str_replace('.', '', $v);
		$changed = false;
		foreach(array($dir.'/php.ini', $dir.'/php.d/10-opcache.ini', $dir.'/php.d/40-apcu.ini') as $f)
			if(isset($ini_sums_before[$f]) && $ini_sums_before[$f] !== trim((string)shell_exec('md5sum '.escapeshellarg($f).' 2>/dev/null')))
				$changed = true;
		if(!$changed)
			continue;
		$svc = addon_fpm_service($ini, $v);
		// only a running service: a version with no sites may be stopped on purpose
		if(trim((string)shell_exec('systemctl is-active '.escapeshellarg($svc).' 2>/dev/null')) !== 'active')
			continue;
		$bin = ($v == $ini['php']) ? '/usr/sbin/php-fpm' : '/opt/remi/php'.str_replace('.', '', $v).'/root/usr/sbin/php-fpm';
		$o = array();
		exec('sudo -n '.escapeshellarg($bin).' -t 2>&1', $o, $rc);
		if($rc === 0)
			exec('sudo -n systemctl reload '.escapeshellarg($svc).' 2>&1', $o, $rc);
		if($rc === 0)
			$reloaded[] = $v;
		else
			$reload_failed[] = $v;
	}
	if($reloaded)
		$successmsg .= ' PHP-FPM '.implode(', ', $reloaded).' reloaded.';
	if($reload_failed)
		$errmsg = 'Saved, but PHP-FPM '.implode(', ', $reload_failed).' could not be reloaded; the change applies after its next restart.';
}

if($errmsg == '' && $successmsg == '') {
    // All ok
    #error_log(date("Y-m-d H:i:s").substr((string)microtime(), 1, 8)." ".$_SERVER["REMOTE_ADDR"]." ".auth_user()." create forwarder $email -> $forward\n", 3, '../log/route_log');
	$successmsg =  "No change was made in php.ini";
}
?>
