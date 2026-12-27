<?php
    include('templates/header.php'); 

    $results = $db->query('SELECT count(*) as nb FROM accounts');
    $row = $results->fetchArray();
    $nb_accounts = (int)($row["nb"]);
    /* Add or replace > Let's Encrypt > DNS (DNS-01) writes a TXT record here ('' = no provider) */
    $le_dns_provider = dns_provider_load($db);
    $le_dns_label = $le_dns_provider === 'none' ? '' : ssl_certbot_dns_label($le_dns_provider);

	#$certbot_certs = `sudo certbot certificates 2>&1 | grep 'Certificate Name:' | awk {'print $3'}`;
	#$certbot_certs = explode("\n", trim($certbot_certs));
    #echo '<pre>'; print_r($certbot_certs); exit;
?>
        <!-- Page title -->
        <div class="page-header d-print-none">
            <div class="row align-items-center">
            	<div class="col" style="padding-left:22px;">
					<!-- Page pre-title -->
					<div class="page-pretitle">
						SSL / TLS
					</div>
					<h2 class="page-title" style="white-space:nowrap">
						List SSL <span class="d-none d-sm-inline">&nbsp;/ TLS</span> Certificates
					</h2>
					<div style="width:450px;float:left;">
					Cerbot auto-renew:
					<?
						$output = trim(shell_exec("sudo systemctl list-unit-files --type=timer --all certbot-renew.timer | grep 'certbot-renew.timer' | awk {'print $2'}"));
						if( $output=='enabled' ) {
					?>					
					<span class="badge bg-success sm" style="position:relative;top:-2px;">enabled</span> &nbsp;
					<?  } else { ?>
					<span class="badge bg-danger sm" style="position:relative;top:-2px;">disabled</span>
					<?  
						} 
					
						if(is_file('/etc/letsencrypt/renewal-hooks/post/reqad.sh')) { 
							echo '<span class="d-none d-sm-inline">Reqad SSL renewal-hook present.</span>'; 
						} else {
							/* certificates readable, private keys not (fix_letsencrypt_perms.sh; never chmod -R a+rx) */
							shell_exec("echo -e '#!/bin/bash\nbash /usr/local/reqad/scripts/update/fix_letsencrypt_perms.sh\n/usr/local/reqad/scripts/update_email_sni\nsystemctl restart reqad' | sudo tee /etc/letsencrypt/renewal-hooks/post/reqad.sh");
							shell_exec("sudo chmod +x /etc/letsencrypt/renewal-hooks/post/reqad.sh");
							if(is_file('/etc/letsencrypt/renewal-hooks/post/reqad.sh')) { 
								echo 'Reqad SSL renewal-hook added.'; 
							} else {
								echo 'Reqad SSL renewal-hook cannot be created!'; 
							}
						}
					?>
					</div>
              	</div>
              	<div class="col-auto ms-auto d-print-none">
	                <div class="btn-list">
                  		<a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal-add-ssl">
                    		<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
	                    	Add&nbsp;<span class="d-none d-sm-inline">/ Replace</span>&nbsp;SSL Cert<span class="d-none d-sm-inline">ificate</span>
                  		</a>
                  		<a href="#" class="btn btn-white" data-bs-toggle="modal" data-bs-target="#modal-csr">
                    		<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><circle cx="8" cy="15" r="4"></circle><line x1="10.85" y1="12.15" x2="19" y2="4"></line><line x1="18" y1="5" x2="20" y2="7"></line><line x1="15" y1="8" x2="17" y2="10"></line></svg>
	                    	Generate CSR
                  		</a>
                	</div>
	            </div>
            </div>
        </div>

<?	/* if($nb_accounts == 0 && $certbot_certs == '') { ?>
		<p style="padding:14px;">There are no SSL/TLS certificates on this server.</p>
<? 	} else { */ ?>


<? if(isset($errmsg) && $errmsg != '') { ?>
          <div class="alert alert-warning" role="alert" style="background:#FFE;">
            <div class="d-flex">
				<div style="width:55px;">
                	<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-danger icon-md" width="48" height="48" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><path d="M12 9v2m0 4v.01"></path><path d="M5 19h14a2 2 0 0 0 1.84 -2.75l-7.1 -12.25a2 2 0 0 0 -3.5 0l-7.1 12.25a2 2 0 0 0 1.75 2.75"></path></svg>
             	</div>
             	<div>
				 <h3 class="text-danger" style="margin-top:6px;margin-bottom:0">Error</h3>
				 <div class="text-danger"><?=str_replace('Error: ', '', clean($errmsg));?></div>
              	</div>
            </div>
          </div>
<? } ?>
<? if(isset($successmsg) && $successmsg != '') { ?>
          <div class="alert alert-success" role="alert" style="background:#EFE;">
            <div class="d-flex">
				<div style="width:55px;">
					<svg xmlns="http://www.w3.org/2000/svg" class="icon mb-2 text-success icon-md icon-tabler-circle-check" width="48" height="48" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"/><circle cx="12" cy="12" r="9" /><path d="M9 12l2 2l4 -4" /></svg>
              	</div>
              	<div>
                	<h3 class="text-success" style="margin-top:6px;margin-bottom:0">Success</h3>
                	<div class="text-success"><?=clean($successmsg);?></div>
              	</div>
            </div>
          </div>
<? } ?>
<?
	/* Hosting accounts + addon domains + this server's hostname. Addon domains
	   have no accounts row, so an accounts-only query left them off the page
	   and out of the add/replace picker below. */
	$sslcert = ssl_domain_list($db, $ini);
	$ssl_items = 20;	// certificates per page; a row's details are read only once its page is shown
	$nb_ssl = count($sslcert);

/*		
	foreach($certbot_certs as $certbot_domain) {
		// only check domains that are not in accounts list
		#if(!array_key_exists($certbot_domain, $sslcert)) {
		if(!in_array($certbot_domain, $sslcert)) {
			$sslcert[] = $certbot_domain;
		}
	}
*/		

	#echo '<pre>'; print_r($sslcert); exit;
?>

		<div class="col-12">
            <div class="card">
		        <!-- div class="card-header">
	                <h3 class="card-title text-nowrap">List Accounts</h3>
                    <div class="ms-auto text-muted">
                      Search:
                      <div class="ms-2 d-inline-block">
                        <input type="text" class="form-control form-control-sm" aria-label="Search email" size="10">
                      </div>
                    </div>
                </div -->
                <div class="table-responsive">
                  <table class="table table-vcenter card-table">
                    <thead>
                      <tr>
                        <th style="background-color:#DEF;">ID</th>
                        <th style="background-color:#DEF;">Domain</th>
                        <th style="background-color:#DEF;">Common Name</th>
                        <th style="background-color:#DEF;">Certificate</th>
                        <th style="background-color:#DEF;">CA</th>
                        <th style="background-color:#DEF;">Expiration Date</th>
                        <th class="w-1" style="background-color:#DEF;"></th>
                      </tr>
					<? if($nb_ssl > 1) { ?>
                      <tr style="background-color:#FFF;">
                        <td style="padding:4px 8px;">&nbsp;</td>
                        <td style="padding:4px 8px;">
                          <div style="position:relative;">
                            <input type="text" id="ssl-search" class="form-control" placeholder="Filter domains..." style="padding:6px;padding-right:26px;line-height:8pt;font-size:10pt;border:none;" autocomplete="off">
                            <button id="ssl-search-clear" type="button" title="Clear" style="display:none;position:absolute;right:7px;top:50%;transform:translateY(-50%);background:none;border:none;padding:0;cursor:pointer;color:#aaa;font-size:15px;line-height:1;">&#x2715;</button>
                          </div>
                        </td>
                        <td colspan="5" style="padding:4px 8px;"></td>
                      </tr>
					<? } ?>
                    </thead>
                    <tbody>
                    <?
						$i=0;
						foreach($sslcert as $cn) {
							$i++;
							$cn2 = str_replace('.', '_', $cn);
                    ?>
                      <tr id="tr_<?=$cn2;?>" class="ssl-row" data-idx="<?=$i;?>" data-domain="<?=h($cn);?>" style="<?=$i>$ssl_items?'display:none':'';?>">
                        <td data-label="ID" style="min-width:30px;">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted"><?=$i;?>.</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="domain" style="min-width:180px;">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium" title=""><?=$cn;?></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="cn">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium" id="domains_<?=$cn2;?>" style="min-width:300px;"><div style="width:300px;height:10px;" class="loading"></div></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="cert">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium" id="cert_<?=$cn2;?>" style="min-width:100px;"><div style="width:100px;height:10px;" class="loading"></div></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="ca">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium" id="ca_<?=$cn2;?>" style="min-width:200px;"><div style="width:200px;height:10px;" class="loading"></div></div>
                            </div>
                          </div>
                        </td>
                        <td data-label="expiration">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium" id="expire_<?=$cn2;?>" style="min-width:180px;"><div style="width:180px;height:10px;" class="loading"></div></div>
                            </div>
                          </div>
                        </td>
                        <td>
                          <div class="btn-list flex-nowrap" id="excl_<?=$cn2;?>" style="min-width:100px;">
							<div style="width:50px;height:10px;background:#EEE;"></div>
                          </div>
                        </td>
                      </tr>
                      <? } /* ?>
                      <tr>
                        <td data-label="ID">
                          <div class="d-flex">
                            <div class="flex-fill">
                              <div class="text-muted">2.</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="Domain">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              <div class="font-weight-medium">example2.com</div>
                            </div>
                          </div>
                        </td>
                        <td data-label="User">
                          <div class="d-flex py-1 align-items-center">
                            <div class="flex-fill">
                              user2
                            </div>
                          </div>
                        </td>
                        <td data-label="Usage">
                          <div class="d-flex">
                            <div><strong>7.99 GB </strong>of 8 GB</div>
                          </div>
                          <div class="progress progress-xs">
                            <div class="progress-bar bg-danger" role="progressbar" style="width: 99%"></div>
                          </div>
                        </td>
                        <td class="text-muted" data-label="Status">
                          <span class="badge bg-success">Active</span>
                        </td>
                        <td>
                          <div class="btn-list flex-nowrap">
                            <a href="#" class="btn btn-white">
                              Edit
                            </a>
                          </div>
                        </td>
                      </tr><? */ ?>
                    </tbody>
                  </table>
                </div>
                <!-- the count and the pages are drawn by the script (renderSslFooter) -->
                <div id="ssl-footer" class="card-footer d-flex flex-wrap align-items-center gap-2">
                  <p id="ssl-count" class="m-0 text-muted">Total: <?=$nb_ssl;?> domain<?=$nb_ssl!=1?'s':'';?>.</p>
                  <ul id="ssl-pages" class="pagination m-0 ms-auto"></ul>
                </div>
              </div>
            </div>
			<?  #} ?>

            </div>
          </div>
        </div>
      </div>
    </div>

	<form method="post" action="/" id="update-ssl" class="needs-validation" novalidate>
    <input type="hidden" name="action" value="update-ssl">
    <div class="modal modal-blur fade" id="modal-add-ssl" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Add or replace SSL/TLS certificate</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>Select the domain name to check current status and then you can add or replace SSL/TLS certificate.</p>
            <div class="mb-3">
            	<label class="form-label">Domain Name</label>
			  	<select name="domain" id="domain" class="form-select">
				  <option value=""></option>
					<? foreach ($sslcert as $domain) { ?>
					<option value="<?=$domain;?>"><?=$domain;?></option>
					<? } ?>
              	</select>              
				<div class="invalid-feedback" id="invalid-domain">
                		Please select a domain name.
          		</div>
            </div>
            <div class="mb-3" id="existing">
            	<label class="form-label">Existing certificate:</label>
				<div id="certificate"></div>
            </div>
            <div class="mb-3" id="replace">
            	<label class="form-label">Replace with certificate:</label>
				<div id="choosecert">
					<div class="form-selectgroup form-selectgroup-boxes d-flex flex-column">
					<label class="form-selectgroup-item flex-fill">
					<input type="radio" name="ssltype" id="ssltype1" value="letsencrypt" class="form-selectgroup-input">
					<div class="form-selectgroup-label d-flex align-items-center p-3">
						<div class="me-3">
							<span class="form-selectgroup-check"></span>
						</div>
						<div>
							Let's Encrypt
						</div>
					</div>
					</label>
					<label class="form-selectgroup-item flex-fill">
					<input type="radio" name="ssltype" id="ssltype2" value="own" class="form-selectgroup-input">
					<div class="form-selectgroup-label d-flex align-items-center p-3">
						<div class="me-3">
							<span class="form-selectgroup-check"></span>
						</div>
						<div>
							Use your own SSL/TLS certificate and private key
						</div>
					</div>
					</label>
					</div>
					<div id="le-method" class="mt-3" style="display:none;">
						<label class="form-label">Authenticator</label>
						<div class="form-selectgroup form-selectgroup-boxes d-flex flex-column">
						<label class="form-selectgroup-item flex-fill">
							<input type="radio" name="le-method" value="http" class="form-selectgroup-input" checked>
							<div class="form-selectgroup-label d-flex align-items-center p-2">
								<div class="me-3"><span class="form-selectgroup-check"></span></div>
								<div class="text-start"><strong>Web server (HTTP-01)</strong><div class="text-muted small">Let's Encrypt fetches a file from the site, so the domain must point to this server.</div></div>
							</div>
						</label>
						<label class="form-selectgroup-item flex-fill">
							<input type="radio" name="le-method" value="dns" class="form-selectgroup-input"<?=$le_dns_label === '' ? ' disabled' : '';?>>
							<div class="form-selectgroup-label d-flex align-items-center p-2">
								<div class="me-3"><span class="form-selectgroup-check"></span></div>
								<div class="text-start"><strong>DNS (DNS-01)</strong><div class="text-muted small"><?=$le_dns_label === ''
									? 'No DNS provider is set (Settings &gt; DNS Settings).'
									: 'A TXT record is written at '.htmlspecialchars($le_dns_label).'. Works before the domain points here, and allows wildcard aliases.';?></div></div>
							</div>
						</label>
						</div>
					</div>
					<div id="le-check" class="mt-2" style="display:none;"></div>
					<div id="le-run" class="mt-3" style="display:none;">
						<h4 class="mb-2 d-flex align-items-center"><span id="le-run-title"></span><span id="le-elapsed" class="text-muted small fw-normal ms-2"></span></h4>
						<pre id="le-out" class="cb-pre mb-2"></pre>
						<div id="le-result"></div>
					</div>
				</div>
				<div id="uploadcert">
					<br>Certificate:<br>
					<textarea id="newcert" name="newcert" style="font-family:monospace;width:100%;padding:10px;vertical-align:bottom;min-height:120px;" placeholder="-----BEGIN CERTIFICATE-----"></textarea>
					<br><br>
					<input type="button" id="loadkey" class="btn btn-sm btn-primary" style="float:right;margin-bottom:4px;" value="Load existing key" />
					Private key: 
					<br>
					<textarea id="privkey" name="privkey" style="font-family:monospace;width:100%;padding:10px;vertical-align:bottom;min-height:120px;" placeholder="-----BEGIN PRIVATE KEY-----"></textarea>
				</div>
            </div>
			<div id="certerror" class="alert alert-warning" role="alert" style="background:#FEE;">
				<div id="certerrormsg" class="text-danger"></div>
            </div>
          </div>
          <div class="modal-footer">
            <a href="#" id="ssl-cancel" class="btn btn-link link-secondary" data-bs-dismiss="modal">
              Cancel
            </a>
            <button type="button" id="ssl-close" class="btn btn-primary" data-bs-dismiss="modal" style="display:none">Close</button>
            <button id="submit-btn" class="btn btn-primary" type="submit"><svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg> Update SSL</button>
          </div>
        </div>
      </div>
    </div>
</form>

    <!-- Details of a certificate certbot keeps: why its renewal failed, how it is
         checked (HTTP or DNS), its names, Renew / Save with certbot's output.
         Filled by the script, text only (.text()). -->
    <div class="modal modal-blur fade" id="modal-certbot" tabindex="-1" role="dialog" aria-hidden="true" data-bs-keyboard="false">
      <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">Certificate of <span id="cb-domain"></span></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div id="cb-loading" class="text-muted"><span class="spinner-border spinner-border-sm me-2"></span><span class="cb-load-text"></span></div>
            <div id="cb-body" style="display:none;">
              <div id="cb-failed" class="alert alert-danger" style="display:none;">
                <h4 class="alert-title" id="cb-failed-title"></h4>
                <div id="cb-failed-why" class="mb-1"></div>
                <a href="#" id="cb-failed-more" class="small"></a>
                <pre id="cb-failed-log" class="cb-pre mt-2 mb-0" style="display:none;"></pre>
              </div>
              <div id="cb-warn" class="alert alert-danger" style="display:none;"></div>
              <div class="cb-sum mb-2" id="cb-sum"></div>
              <div class="mb-3" id="cb-covers"></div>

              <fieldset id="cb-settings">
              <h3 class="mb-2">Authenticator</h3>
              <div class="form-selectgroup form-selectgroup-boxes d-flex flex-column mb-2">
                <label class="form-selectgroup-item flex-fill">
                  <input type="radio" name="cb-method" value="http" class="form-selectgroup-input">
                  <div class="form-selectgroup-label d-flex align-items-center p-2">
                    <div class="me-3"><span class="form-selectgroup-check"></span></div>
                    <div class="text-start"><strong>Web server (HTTP-01)</strong><div class="text-muted small" id="cb-http-text"></div></div>
                  </div>
                </label>
                <label class="form-selectgroup-item flex-fill">
                  <input type="radio" name="cb-method" value="dns" class="form-selectgroup-input">
                  <div class="form-selectgroup-label d-flex align-items-center p-2">
                    <div class="me-3"><span class="form-selectgroup-check"></span></div>
                    <div class="text-start"><strong>DNS (DNS-01)</strong><div class="text-muted small" id="cb-dns-text"></div></div>
                  </div>
                </label>
                <label class="form-selectgroup-item flex-fill" id="cb-other" style="display:none;">
                  <input type="radio" name="cb-method" value="other" class="form-selectgroup-input" disabled>
                  <div class="form-selectgroup-label d-flex align-items-center p-2">
                    <div class="me-3"><span class="form-selectgroup-check"></span></div>
                    <div class="text-start"><strong>Other</strong><div class="text-muted small" id="cb-other-text"></div></div>
                  </div>
                </label>
              </div>

              <h3 class="mt-3 mb-2">Names on the certificate</h3>
              <div id="cb-names" class="mb-3"></div>
              <label class="form-label" for="cb-add">Add more subdomains</label>
              <div class="input-group mb-1">
                <input type="text" id="cb-add" class="form-control" placeholder="blog or blog.example.com" autocomplete="off">
                <button class="btn btn-white" type="button" id="cb-add-btn">Add</button>
              </div>
              <div class="mb-2"><a href="#" id="cb-add-wild" class="small" style="display:none;"></a></div>
              <div id="cb-errors" class="text-danger small mb-2" style="display:none;"></div>
              <div id="cb-warnings" class="alert alert-danger mb-2" style="display:none;"></div>
              </fieldset>

              <div id="cb-run" class="mt-3" style="display:none;">
                <h4 class="mb-2 d-flex align-items-center"><span id="cb-run-title"></span><span id="cb-elapsed" class="text-muted small fw-normal ms-2"></span></h4>
                <pre id="cb-out" class="cb-pre mb-2"></pre>
                <div id="cb-run-result"></div>
              </div>
            </div>
          </div>
          <div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary me-auto" data-bs-dismiss="modal">Close</a>
            <button type="button" class="btn btn-primary" id="cb-go" disabled>Renew now</button>
          </div>
        </div>
      </div>
    </div>

    <div class="modal modal-blur fade" id="modal-csr" tabindex="-1" role="dialog" aria-hidden="true">
      <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" style="font-size:16pt;margin:40px 0 15px 0;">Generate a Certificate Signing Request (CSR)</h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <p>Pick a domain of this server or type any other (<code>*.example.com</code> for a wildcard). A new private key and its CSR are made; send the CSR to the certificate authority, then install the certificate you get back with <b>Add / Replace SSL Certificate</b> and this private key.</p>
            <div class="mb-3">
              <label class="form-label">Domain Name</label>
              <select id="csr-domain">
                <option value=""></option>
                <? foreach ($sslcert as $domain) { ?>
                <option value="<?=h($domain);?>"><?=h($domain);?></option>
                <? } ?>
              </select>
            </div>
            <div class="mb-3">
              <label class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="csr-advanced">
                <span class="form-check-label">Advanced: more domains in the request (SAN certificate)</span>
              </label>
            </div>
            <div id="csr-advanced-box" style="display:none;">
              <p class="text-muted">Most certificate authorities need only one domain in the CSR and add the others (www. too) when you order. Add names here only when yours asks for them in the CSR.</p>
              <div class="mb-3" id="csr-www-row">
                <label class="form-check">
                  <input class="form-check-input" type="checkbox" id="csr-www">
                  <span class="form-check-label">Also include <b id="csr-www-name">www.</b></span>
                </label>
              </div>
              <div class="mb-3">
                <label class="form-label">Additional domains</label>
                <textarea id="csr-extra" class="form-control" rows="3" style="font-family:monospace;" placeholder="one per line, e.g.&#10;shop.example.com&#10;example.net"></textarea>
              </div>
            </div>
            <div id="csr-error" class="alert alert-warning" role="alert" style="background:#FEE;display:none;">
              <div id="csr-errormsg" class="text-danger"></div>
            </div>
            <div id="csr-result" style="display:none;">
              <div class="mb-3">
                <button type="button" class="btn btn-sm btn-white csr-copy" data-target="#csr-csr" style="float:right;margin-bottom:4px;">Copy</button>
                <label class="form-label">CSR <span class="text-muted" id="csr-csr-file"></span></label>
                <textarea id="csr-csr" readonly style="font-family:monospace;width:100%;padding:10px;min-height:200px;"></textarea>
              </div>
              <div class="mb-3">
                <button type="button" class="btn btn-sm btn-white csr-copy" data-target="#csr-key" style="float:right;margin-bottom:4px;">Copy</button>
                <label class="form-label">Private key <span class="text-muted" id="csr-key-file"></span></label>
                <textarea id="csr-key" readonly style="font-family:monospace;width:100%;padding:10px;min-height:200px;"></textarea>
              </div>
            </div>
          </div>
          <div class="modal-footer">
            <a href="#" class="btn btn-link link-secondary" data-bs-dismiss="modal">Close</a>
            <button id="csr-generate" class="btn btn-primary" type="button">Generate</button>
          </div>
        </div>
      </div>
    </div>

<?php
    include('templates/footer.php');
?>
<link rel="stylesheet" href="./dist/libs/tom-select/dist/css/tom-select.bootstrap5.min.css">
<style>
#modal-csr .ts-wrapper .ts-control { background-color: #fff; border: 1px solid #c8d3e1; border-radius: 4px; padding: 6px 12px; min-height: 38px; }
#modal-csr .ts-wrapper.focus .ts-control { border-color: #6ea8fe; box-shadow: 0 0 0 0.2rem rgba(38,143,255,.25); }
#modal-csr .ts-dropdown { background-color: #fff; }
#modal-csr .ts-dropdown .option, #modal-csr .ts-dropdown .create { padding: 6px 12px; }
#modal-csr .ts-dropdown .active { background-color: #206bc4; color: #fff; }
.cb-pre { white-space: pre-wrap; word-break: break-word; max-height: 320px; overflow: auto; font-size: 9pt; background: #f6f8fb; color: #232e3c; border: 1px solid #e6e7e9; padding: 8px 10px; }
#cb-names .cb-name { border-bottom: 1px solid #eef0f3; }
#le-check.alert-danger, #modal-certbot .alert-danger { background: #fcebeb; color: #d63939; border: 1px solid #f5c2c2; box-shadow: none; }
#modal-certbot .alert-danger .alert-title { color: #d63939; }
#cb-names .cb-name.cb-off .form-check-label { color: #9aa0ac; }
.cb-sum { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; }
.cb-tile { border: 1px solid #e6e7e9; border-radius: 6px; padding: 10px 12px; background: #fff; }
.cb-tile-k { font-size: 11px; text-transform: uppercase; letter-spacing: .04em; color: #9aa0ac; }
.cb-tile-v { font-size: 16px; font-weight: 600; line-height: 1.4; margin-bottom: 2px; }
.cb-tile-s { font-size: 12px; color: #6e7582; }
@media (max-width: 575px) { .cb-sum { grid-template-columns: 1fr; } }
.ssl-row .cb-badge { cursor: pointer; }
</style>
<script src="./dist/libs/tom-select/dist/js/tom-select.complete.min.js"></script>
<script>
jQuery(document).ready(function () {
	'use strict';
	/* Generate CSR: pick one of the server's domains or type any other */
	var csrDomain = new TomSelect('#csr-domain', {
		placeholder: 'Select or type a domain name...',
		create: function(input) { input = input.trim().toLowerCase(); return { value: input, text: input }; },
		createOnBlur: true,
		persist: false,
		maxItems: 1,
		allowEmptyOption: true,
		render: { option_create: function(data, escape) { return '<div class="create">Use <b>' + escape(data.input.trim().toLowerCase()) + '</b></div>'; } },
		onChange: function(value) { csrWww(value); $('#csr-error').hide(); }
	});
	function csrWww(d) {
		d = (d || '').trim().toLowerCase();
		$('#csr-www-name').text('www.' + (d || '<domain>'));
		/* a wildcard covers www already; www.x needs no www.www.x */
		$('#csr-www-row').toggle(d.substr(0, 2) !== '*.' && d.substr(0, 4) !== 'www.');
	}
	$('#csr-advanced').on('change', function() { $('#csr-advanced-box').toggle(this.checked); });
	$('#modal-csr').on('show.bs.modal', function() {
		csrDomain.clear();
		csrWww('');
		$('#csr-advanced, #csr-www').prop('checked', false);
		$('#csr-advanced-box').hide();
		$('#csr-extra').val('');
		$('#csr-error').hide();
		$('#csr-result').hide();
		$('#csr-csr, #csr-key').val('');
		$('#csr-generate').prop('disabled', false).text('Generate');
	});
	$('#csr-generate').on('click', function() {
		var domain = (csrDomain.getValue() || '').trim();
		$('#csr-error').hide();
		if(domain === '') {
			$('#csr-errormsg').text('Please select or type a domain name.');
			$('#csr-error').show();
			return;
		}
		var btn = $(this);
		btn.prop('disabled', true).text('Generating...');
		/* more names only while Advanced is on */
		var extra = [];
		if($('#csr-advanced').is(':checked')) {
			if($('#csr-www').is(':checked') && $('#csr-www-row').is(':visible')) extra.push('www.' + domain.toLowerCase());
			extra.push($('#csr-extra').val());
		}
		$.post('./ajax-ssl/', { action: 'ajax-ssl-csr', domain: domain, extra: extra.join('\n') }, null, 'json')
		.done(function(r) {
			if(r && r.error) {
				$('#csr-errormsg').text(r.error);
				$('#csr-error').show();
				return;
			}
			$('#csr-csr').val(r.csr);
			$('#csr-key').val(r.key);
			$('#csr-csr-file').text('- saved as ' + r.csr_file);
			$('#csr-key-file').text('- saved as ' + r.key_file);
			$('#csr-result').show();
		})
		.fail(function(x) {
			$('#csr-errormsg').text('The request failed (' + x.status + ').');
			$('#csr-error').show();
		})
		.always(function() { btn.prop('disabled', false).text('Generate'); });
	});
	$('.csr-copy').on('click', function() {
		var ta = $($(this).data('target')), b = $(this);
		var done = function() { b.text('Copied'); setTimeout(function() { b.text('Copy'); }, 1500); };
		if(navigator.clipboard) navigator.clipboard.writeText(ta.val()).then(done);
		else { ta[0].select(); document.execCommand('copy'); done(); }
	});
});
</script>
<script>
jQuery(document).ready(function () {
	'use strict';
	$('#existing').hide();
	$('#replace').hide();
	$("#uploadcert").hide();
	$("#choosecert").hide();
	$("#certerror").hide();

	/* A row's certificate is read when its page is first shown (one request
	   per domain), not for every domain when the page opens. */
	var sslWarn = '<svg xmlns="http://www.w3.org/2000/svg" class="icon icon-tabler icon-tabler-alert-triangle" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"> <path stroke="none" d="M0 0h24v24H0z" fill="none"></path> <path d="M10.24 3.957l-8.422 14.06a1.989 1.989 0 0 0 1.7 2.983h16.845a1.989 1.989 0 0 0 1.7 -2.983l-8.423 -14.06a1.989 1.989 0 0 0 -3.4 0z"></path> <path d="M12 9v4"></path> <path d="M12 17h.01"></path> </svg>';
	function loadSslRow(row) {
		var $row = $(row);
		if ($row.data('loaded')) return;
		$row.data('loaded', 1);
		var cn2 = $row.attr('id').substr(3);
		jQuery.ajax({
			method: "POST",
			url: "./ajax-ssl/",
			data: { action: 'ajax-ssl', info: 1, domain: $row.attr('data-domain') }
		}).done(function( msg ) {
			const certinfo = msg.split('|');
			$('#domains_' + cn2).html(certinfo[0]);
			$('#cert_' + cn2).html(certinfo[1]);
			$('#ca_' + cn2).html(certinfo[2]);
			$('#expire_' + cn2).html(certinfo[3]);
			$('#excl_' + cn2).html('');
			/* self-signed: Replace opens Add or replace SSL with this domain chosen */
			if (String(certinfo[2] || '').indexOf('self-signed') >= 0)
				$('<button type="button" class="btn btn-sm btn-white ssl-replace" title="Get a Let\'s Encrypt certificate or install your own">Replace</button>').appendTo('#excl_' + cn2);
			/* expired: "Expired N days ago" in red with the warning sign (sslExpired), instead of the date */
			$row.data('expired', certinfo[3] !== '-' && parseInt(certinfo[4], 10) <= 0 ? -parseInt(certinfo[4], 10) : -1);	// '-' = no certificate here
			sslExpired($row, '');
			$row.css('background-color', $row.data('expired') >= 0 ? '#fcebeb' : '');
			/* a certificate certbot keeps: Details (why a renewal failed, renew, names, method) */
			var cbName = certinfo[5] || '', cbStatus = $.trim(certinfo[6] || '');
			if (cbName) {
				$('<button type="button" class="btn btn-sm btn-white ssl-details" title="Renewal, names and how Let\'s Encrypt checks them">Details</button>').appendTo('#excl_' + cn2);
				cbBadge($row, cbStatus);
				/* renewing in the background: read the row again until it is done */
				if (cbStatus === 'running')
					setTimeout(function () { if (!follows[$row.attr('data-domain')]) cbReloadRow($row.attr('data-domain')); }, 10000);
			}
			/* one certbot does not keep (your own, bought, copied by a transfer): Details without its settings */
			else if ($.trim(certinfo[7] || '') === 'own')
				$('<button type="button" class="btn btn-sm btn-white ssl-details" title="Issuer, names and renewal">Details</button>').appendTo('#excl_' + cn2);
			/* add-ons add their buttons (filter ssl.page) */
			$(document).trigger('reqad:ssl-row', [$row, $row.attr('data-domain'), cn2]);
		}).fail(function () {
			$row.removeData('loaded');	// try again when the page is shown next time
		});
	}

	/* ---- certbot's own certificates: the Details dialog ----
	   Why the last renewal failed, how Let's Encrypt checks the names (HTTP-01
	   through the web server, DNS-01 through the DNS provider: wildcards),
	   which names, and Renew / Save with certbot's output as it comes. Every
	   text from the server goes in with .text(). */
	var cb = { domain: '', seq: 0 };
	var follows = {};	// domain -> { run, offset } being followed
	function certbotAsk(domain, op, data) {
		return $.post('./ajax-ssl/', $.extend({ action: 'ajax-ssl-certbot', op: op, domain: domain }, data || {}), null, 'json');
	}
	function cbRowOf(domain) {
		return $('.ssl-row').filter(function () { return $(this).attr('data-domain') === domain; });
	}
	function cbReloadRow(domain) {
		var $r = cbRowOf(domain);
		if ($r.length && $r.is(':visible')) { $r.removeData('loaded'); loadSslRow($r[0]); }
	}
	function sslExpired($row, status) {
		var ago = $row.data('expired');
		if (ago === undefined || ago < 0) return false;
		var txt = ago === 0 ? 'Expired today' : 'Expired ' + cbPlural(ago, 'day') + ' ago';
		var $t = $('<span class="text-red">').text(status === 'failed' ? txt + ', renewal failed' : txt);
		if (status === 'failed') $t.addClass('ssl-details').attr('title', 'The last renewal failed. Click for the reason.').css('cursor', 'pointer');
		$('#expire_' + $row.attr('id').substr(3)).html(sslWarn.replace('icon-tabler-alert-triangle', 'icon-tabler-alert-triangle text-red')).append('\n').append($t);
		return true;
	}
	function cbBadge($row, status) {
		var $exp = $('#expire_' + $row.attr('id').substr(3));
		$exp.find('.cb-badge').remove();
		if (status !== 'running' && sslExpired($row, status)) return;	// expired: the text says it
		if (status === 'failed')
			$('<span class="badge border bg-red-lt ms-1 cb-badge ssl-details" title="The last renewal failed. Click for the reason.">Renewal failed</span>').appendTo($exp);
		else if (status === 'running')
			$('<span class="badge border bg-blue-lt ms-1 cb-badge ssl-details" title="certbot is working on it. Click to follow.">Renewing…</span>').appendTo($exp);
	}
	function cbPlural(n, w) { return n + ' ' + w + (n === 1 ? '' : 's'); }
	/* a wildcard is only possible with DNS: with the web server it stays unticked (its tick comes back with DNS) */
	function cbWildOff(n) { return n.indexOf('*.') === 0 && cb.method === 'http'; }
	function cbNamesOn() { return (cb.order || []).filter(function (n) { return cb.on[n] && !cbWildOff(n); }); }
	function cbChanged() {
		return !!cb.orig && (cb.method !== cb.orig.method || cbNamesOn().slice().sort().join(',') !== cb.orig.names);
	}
	function cbBusy() { return !!cb.run && !cb.runDone; }

	function cbOpen(domain) {
		cb = { domain: domain, seq: 0, d: null, order: [], on: {}, method: '', orig: null, chk: null, checking: false, run: '', runDone: false, ranHere: false };
		$('#cb-domain').text(domain);
		$('#cb-loading').show().find('.spinner-border').show();
		$('#cb-loading .cb-load-text').text('Reading the certificate…');
		$('#cb-body, #cb-run').hide();
		$('#cb-out').text('').show();
		$('#cb-run-result').empty();
		$('#cb-go').prop('disabled', true).text('Renew now');
		bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-certbot')).show();
		cbLoad();
	}
	function cbLoad() {
		var domain = cb.domain;
		certbotAsk(domain, 'details').done(function (r) {
			if (cb.domain !== domain) return;
			if (r && r.ok && r.data.own) return cbRenderOwn(r.data);
			if (!r || !r.ok || !r.data.renewable) {
				$('#cb-loading .spinner-border').hide();
				$('#cb-loading .cb-load-text').text(r && r.error ? r.error : 'certbot does not keep this certificate.');
				return;
			}
			cbRender(r.data);
			if (r.data.running && r.data.run_id && !cb.run) cbFollow(domain, r.data.run_id, true);
		}).fail(function () {
			if (cb.domain !== domain) return;
			$('#cb-loading .spinner-border').hide();
			$('#cb-loading .cb-load-text').text('The certificate could not be read.');
		});
	}
	function cbTile(k, v, badge, tone, sub) {
		var $s = $('<div class="cb-tile-s">');
		if (badge) $('<span class="badge border me-1">').addClass('bg-' + tone + '-lt').text(badge).appendTo($s);
		$s.append(document.createTextNode(sub || ''));
		$('<div class="cb-tile">').append($('<div class="cb-tile-k">').text(k)).append($('<div class="cb-tile-v">').text(v)).append($s).appendTo('#cb-sum');
	}
	function cbTileUntil(d) {
		var now = Date.now() / 1000;
		if (d.until && d.until < now)
			cbTile('Expired on', d.until_when, 'Expired', 'red', cbPlural(Math.floor((now - d.until) / 86400), 'day') + ' ago');
		else if (d.until) {
			var left = Math.floor((d.until - now) / 86400);
			cbTile('Expires on', d.until_when, left <= 30 ? 'Expires soon' : 'Valid', left <= 30 ? 'yellow' : 'green', cbPlural(left, 'day') + ' left');
		} else
			cbTile('Expires on', '?', '', '', '');
		cbTile('Issued on', d.from_when || '?', '', '', d.issuer || '');
	}
	function cbCovers(names) {
		var $cov = $('#cb-covers').empty();
		names.forEach(function (n) { $('<span class="badge border bg-blue-lt me-1 mb-1">').text(n).appendTo($cov); });
		return $cov;
	}
	/* a certificate certbot does not renew: what it is and who renews it; Replace opens Add or replace */
	function cbRenderOwn(d) {
		cb.d = d;
		cb.own = true;
		$('#cb-loading, #cb-failed, #cb-settings').hide();
		$('#cb-body').show();
		$('#cb-sum').empty();
		cbTileUntil(d);
		if (d.kind === 'auto')
			cbTile('Renewal', "Let's Encrypt", '', '', 'replaces it from ' + d.renew_days + ' days before it expires');
		else if (d.kind === 'certbot')
			cbTile('Renewal', 'Not set up', '', '', 'certbot has no renewal settings for it');
		else
			cbTile('Renewal', 'By you', '', '', 'Reqad does not renew it');
		var $cov = cbCovers(d.names);
		$('<div class="text-muted small mt-1">').text('File: ' + d.file).appendTo($cov);
		var w = (d.warnings || []).slice();
		if (d.tried) w.unshift("Getting a Let's Encrypt certificate failed on " + d.tried.when + ': ' + d.tried.e);
		var $w = $('#cb-warn').empty().toggle(w.length > 0);
		w.forEach(function (t) { $('<div>').text(t).appendTo($w); });
		$('#cb-go').text('Replace').attr('title', "Install the next one, or get a Let's Encrypt certificate").prop('disabled', false);
	}
	function cbRender(d) {
		cb.d = d;
		$('#cb-loading').hide();
		$('#cb-body, #cb-settings').show();
		var last = d.last, run = d.run;

		/* the last attempt failed and no certificate came since */
		$('#cb-failed, #cb-warn').hide();
		if (d.failed_now && !cb.ranHere) {
			$('#cb-failed-title').text((last.by === 'hand' ? 'Renewal by hand failed on ' : 'Automatic renewal failed on ') + last.when);
			$('#cb-failed-why').text(last.why);
			$('#cb-failed-log').text((last.log || []).join('\n')).hide();
			$('#cb-failed-more').text("Show certbot's output").toggle(!!(last.log && last.log.length));
			$('#cb-failed').show();
		} else if (!cb.ranHere && run && !run.ok && (!last || run.t > last.t)) {
			/* asked by hand, but certbot did not try (another one running...) */
			$('#cb-warn').text(run.when + ': ' + run.message).show();
		}

		/* summary: expires, issued, last renewal (a badge says the state), then the names */
		$('#cb-sum').empty();
		cbTileUntil(d);
		if (last)
			cbTile('Last renewal', last.when, last.result === 'renewed' ? 'Renewed' : 'Failed', last.result === 'renewed' ? 'green' : 'red',
			     last.by === 'hand' ? 'by hand' : 'automatic');
		else
			cbTile('Last renewal', 'Not yet', '', '', 'automatic, from 30 days before it expires');
		var $cov = cbCovers(d.names);
		if (d.lineage !== d.domain) $('<div class="text-muted small mt-1">').text('certbot name: ' + d.lineage).appendTo($cov);

		/* the authenticator */
		$('#cb-http-text').text("Let's Encrypt fetches a file from the site. Every name must point to this server.");
		$('#cb-dns-text').text(d.dns_provider
			? 'A TXT record is written at ' + d.dns_provider + '. Allows *.' + d.domain + '.'
			: 'No DNS provider is set (Settings > DNS Settings).');
		$('input[name=cb-method][value=dns]').prop('disabled', !d.dns_provider);
		$('#cb-other').toggle(d.method === 'other');
		$('#cb-other-text').text('Set up outside the panel (' + (d.authenticator || 'unknown') + '). Renew keeps it.');
		cb.method = d.method;
		$('input[name=cb-method]').prop('checked', false).filter(function () { return this.value === d.method; }).prop('checked', true);

		/* names: the certificate's, then the site's others */
		cb.order = d.names.slice();
		d.offer.forEach(function (n) { if (cb.order.indexOf(n) < 0) cb.order.push(n); });
		cb.on = {};
		d.names.forEach(function (n) { cb.on[n] = true; });
		cb.orig = { method: d.method, names: d.names.slice().sort().join(',') };
		cb.chk = null;
		cbNames();
		cbCheckSoon(0);
	}
	function cbNames() {
		var $l = $('#cb-names').empty();
		cb.order.forEach(function (n) {
			var wildOff = cbWildOff(n);
			var $r = $('<div class="d-flex align-items-start py-1 cb-name">').attr('data-name', n).toggleClass('cb-off', wildOff);
			var $lab = $('<label class="form-check m-0 me-3 flex-shrink-0" style="min-width:230px;">');
			$('<input type="checkbox" class="form-check-input cb-name-on">').prop('checked', !!cb.on[n] && !wildOff).prop('disabled', n === cb.domain || wildOff).appendTo($lab);
			$('<span class="form-check-label">').text(n).appendTo($lab);
			if (n.indexOf('*.') === 0) $('<span class="badge border bg-azure-lt ms-2">').text('wildcard').appendTo($lab);
			if (cb.d.names.indexOf(n) < 0 && cb.on[n] && !wildOff) $('<span class="badge border bg-green-lt ms-2">').text('new').appendTo($lab);
			$r.append($lab).append('<div class="small cb-note flex-fill pt-1"></div>');
			$l.append($r);
		});
		var w = '*.' + cb.domain;
		$('#cb-add-wild').text('+ Add ' + w + ' (every subdomain)').toggle(cb.method === 'dns' && cb.order.indexOf(w) < 0);
		cbNotes();
	}
	function cbNotes() {
		$('#cb-names .cb-name').each(function () {
			var n = $(this).attr('data-name');
			var $n = $(this).find('.cb-note').removeClass('text-success text-danger text-warning text-muted').text('');
			if (cbWildOff(n)) {
				if (cb.on[n] && (cb.d.serves || []).indexOf(n) >= 0)
					$n.addClass('text-danger').text('Only with DNS. Subdomains would get a certificate warning.');
				else
					$n.addClass('text-muted').text('Only with DNS.');
				return;
			}
			if (!cb.on[n]) {
				if (cb.d.names.indexOf(n) >= 0 && (cb.d.serves || []).indexOf(n) >= 0)
					$n.addClass('text-danger').text('Left out, but the site answers for it: visitors would get a certificate warning.');
				else
					$n.addClass('text-muted').text(cb.d.names.indexOf(n) >= 0 ? 'Left out of the new certificate.' : 'Not on the certificate.');
				return;
			}
			if (cb.checking) { $n.addClass('text-muted').text('Checking…'); return; }
			var it = cb.chk && cb.chk.items[n];
			if (it) $n.addClass({ ok: 'text-success', info: 'text-muted', warn: 'text-danger', error: 'text-danger' }[it.level]).text(it.notes.join(' '));
		});
		var errs = (!cb.checking && cb.chk) ? cb.chk.errors : [];
		$('#cb-errors').text(errs.join(' ')).toggle(errs.length > 0);
		var warns = (!cb.checking && cb.chk) ? (cb.chk.warnings || []) : [];
		$('#cb-warnings').empty().append('<strong>Note:</strong> ').append(document.createTextNode(warns.join(' '))).toggle(warns.length > 0);
	}
	function cbButton() {
		var ch = cbChanged(), busy = cbBusy();
		$('#cb-settings').prop('disabled', busy);
		$('#cb-go').text(ch ? 'Save and get the certificate' : 'Renew now')
			.prop('disabled', busy || !cb.d || (ch && (cb.checking || !cb.chk || !cb.chk.can)));
		$('#cb-go').attr('title', ch ? 'The current certificate stays until the new one is issued.'
			: "Asks for a new certificate now, even if it is not due. Let's Encrypt allows 5 a week for the same names.");
	}
	function cbCheckSoon(ms) {
		clearTimeout(cb.timer);
		var seq = ++cb.seq, domain = cb.domain;
		if (cb.method !== 'http' && cb.method !== 'dns') { cb.checking = false; cb.chk = null; cbNotes(); cbButton(); return; }
		cb.checking = true;
		cbNotes();
		cbButton();
		cb.timer = setTimeout(function () {
			certbotAsk(domain, 'check', { method: cb.method, names: cbNamesOn() }).done(function (r) {
				if (seq !== cb.seq || domain !== cb.domain) return;
				cb.checking = false;
				cb.chk = r && r.ok ? r.data : null;
				cbNotes();
				cbButton();
			}).fail(function () {
				if (seq !== cb.seq || domain !== cb.domain) return;
				cb.checking = false;
				cb.chk = null;
				cbNotes();
				cbButton();
			});
		}, ms);
	}
	function cbAdd(n) {
		n = $.trim(n).toLowerCase().replace(/^https?:\/\//, '').replace(/[\/:].*$/, '').replace(/\.+$/, '');
		if (n === '') return;
		if (n === '*') n = '*.' + cb.domain;
		else if (n.indexOf('.') < 0) n = n + '.' + cb.domain;	// "blog" -> blog.<domain>
		if (cb.order.indexOf(n) < 0) cb.order.push(n);
		cb.on[n] = true;
		$('#cb-add').val('');
		cbNames();
		cbCheckSoon(0);
	}
	function cbResult(ok, msg) {
		$('#cb-run-result').empty().append($('<div class="alert mb-0">').addClass(ok ? 'alert-success' : 'alert-danger').text(msg));
	}

	/* follow a run: certbot's lines as they come, then its outcome */
	function cbFollow(domain, run, resumed) {
		var mine = function () { return cb.domain === domain && cb.run === run; };
		if (cb.domain === domain) {
			cb.run = run;
			cb.runDone = false;
			cb.ranHere = true;
			$('#cb-failed, #cb-warn').hide();
			$('#cb-run').show();
			$('#cb-out').text('');
			$('#cb-run-result').empty();
			$('#cb-run-title').empty().append('<span class="spinner-border spinner-border-sm me-2"></span>')
				.append(document.createTextNode(resumed ? 'certbot is working (started earlier)…' : 'certbot is working…'));
			cbButton();
			var el = document.getElementById('cb-run');
			if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
		}
		cbBadge(cbRowOf(domain), 'running');
		if (follows[domain] && follows[domain].run === run) { follows[domain].offset = 0; return; }	// already followed: send it all again
		var f = follows[domain] = { run: run, offset: 0 };
		var t0 = Date.now(), gone = 0;
		var tick = function () {
			certbotAsk(domain, 'output', { run: run, offset: f.offset }).done(function (r) {
				if (!r || !r.ok) return setTimeout(tick, 3000);
				var o = r.data;
				if (mine() && o.text) {
					var pre = document.getElementById('cb-out');
					if (f.offset === 0) pre.textContent = '';
					pre.appendChild(document.createTextNode(o.text));
					pre.scrollTop = pre.scrollHeight;
				}
				f.offset = o.offset;
				if (mine()) {
					var sec = Math.round((Date.now() - (o.started ? o.started * 1000 : t0)) / 1000);
					$('#cb-elapsed').text(Math.floor(sec / 60) + ':' + ('0' + (sec % 60)).slice(-2));
				}
				if (o.done || (!o.running && ++gone >= 2)) {
					delete follows[domain];
					var ok = !!(o.done && o.run && o.run.ok);
					var msg = o.done && o.run ? o.run.message
						: 'certbot stopped without a result. See: journalctl -u reqad-certbot-' + (cb.d && cb.d.lineage ? cb.d.lineage : domain);
					if (mine()) {
						cb.runDone = true;
						$('#cb-run-title').text("certbot's output");
						if (!$('#cb-out').text()) $('#cb-out').text('(nothing)');
						cbResult(ok, msg);
						cbLoad();
					}
					cbBadge(cbRowOf(domain), '');
					cbReloadRow(domain);
					return;
				}
				setTimeout(tick, 2000);
			}).fail(function () { setTimeout(tick, 3000); });	// the panel restarts after a renewal (certbot's post hook)
		};
		setTimeout(tick, 1000);
	}

	$(document).on('click', '.ssl-details', function (e) {
		e.preventDefault();
		cbOpen($(this).closest('tr').attr('data-domain'));
	});
	$('#cb-failed-more').on('click', function (e) {
		e.preventDefault();
		var $l = $('#cb-failed-log').toggle();
		$(this).text($l.is(':visible') ? "Hide certbot's output" : "Show certbot's output");
	});
	/* Escape closes the dialog unless certbot is running (Close still does: the run goes on) */
	document.addEventListener('keydown', function (e) {	// capture: before Bootstrap's own (keyboard is off for this dialog)
		if (e.key !== 'Escape' || !$('#modal-certbot').hasClass('show') || $('.modal.show').not('#modal-certbot').length) return;
		if (cbBusy()) return;	// Bootstrap shakes it: certbot is running
		e.preventDefault();
		e.stopPropagation();
		bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-certbot')).hide();
	}, true);
	$('#modal-certbot').on('change', 'input[name=cb-method]', function () {
		cb.method = this.value;
		cbNames();
		cbCheckSoon(0);
	});
	$('#cb-names').on('change', '.cb-name-on', function () {
		cb.on[$(this).closest('.cb-name').attr('data-name')] = this.checked;
		cbNames();
		cbCheckSoon(500);
	});
	$('#cb-add-btn').on('click', function () { cbAdd($('#cb-add').val()); });
	$('#cb-add').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); cbAdd(this.value); } });
	$('#cb-add-wild').on('click', function (e) { e.preventDefault(); cbAdd('*'); });
	$('#cb-go').on('click', function () {
		if (cb.own) {
			var own = cb.domain, el = document.getElementById('modal-certbot');
			$(el).one('hidden.bs.modal', function () { sslReplace(own); });
			bootstrap.Modal.getOrCreateInstance(el).hide();
			return;
		}
		var domain = cb.domain, ch = cbChanged();
		$(this).prop('disabled', true);
		var req = ch ? certbotAsk(domain, 'save', { method: cb.method, names: cbNamesOn() })
		             : certbotAsk(domain, 'renew', { force: 1 });
		req.done(function (r) {
			if (cb.domain !== domain) return;
			if (!r || !r.ok) {
				$('#cb-run').show();
				$('#cb-run-title').text('');
				$('#cb-out').hide();
				cbResult(false, r && r.error ? r.error : 'certbot could not be started.');
				cbButton();
				return;
			}
			$('#cb-out').show();
			cbFollow(domain, r.data.run, false);
		}).fail(function () {
			cbResult(false, 'certbot could not be started.');
			$('#cb-run').show();
			cbButton();
		});
	});

	var sslStart = 1;
	var sslItems = <?=(int)$ssl_items;?>;
	var svgPrev = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="15 6 9 12 15 18"></polyline></svg>';
	var svgNext = '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="24" height="24" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" fill="none" stroke-linecap="round" stroke-linejoin="round"><path stroke="none" d="M0 0h24v24H0z" fill="none"></path><polyline points="9 6 15 12 9 18"></polyline></svg>';
	var sslQuery = '';
	function renderSslFooter(total) {
		var count, html = '', start = sslStart;
		var what = sslQuery === '' ? 'domains' : 'domains matching &ldquo;' + $('<span>').text(sslQuery).html() + '&rdquo;';
		if (total > sslItems) {
			var pages = Math.ceil(total / sslItems);
			var curPage = Math.floor((start - 1) / sslItems) + 1;
			count = '<span class="d-none d-xl-inline">Showing </span>' + start + ' to ' + Math.min(start + sslItems - 1, total) + ' of ' + total + ' ' + what;
			html += '<li class="page-item' + (start === 1 ? ' disabled' : '') + '"><a class="page-link" href="#" data-start="' + Math.max(1, start - sslItems) + '">' + svgPrev + ' prev</a></li>';
			// 1 2 … 4 5 [6] 7 8 … 57 58 - only a window around the current page
			var shown = {}, last = 0;
			[1, 2, curPage - 2, curPage - 1, curPage, curPage + 1, curPage + 2, pages - 1, pages].forEach(function (p) { if (p >= 1 && p <= pages) shown[p] = 1; });
			Object.keys(shown).map(Number).sort(function (a, b) { return a - b; }).forEach(function (p) {
				if (p - last > 1) html += '<li class="page-item disabled"><span class="page-link">&hellip;</span></li>';
				html += '<li class="page-item' + (p === curPage ? ' active' : '') + '"><a class="page-link" href="#" data-start="' + ((p - 1) * sslItems + 1) + '">' + p + '</a></li>';
				last = p;
			});
			html += '<li class="page-item' + ((start + sslItems) > total ? ' disabled' : '') + '"><a class="page-link" href="#" data-start="' + (start + sslItems) + '">next ' + svgNext + '</a></li>';
		} else if (sslQuery !== '') {
			count = total + ' result' + (total !== 1 ? 's' : '') + ' for &ldquo;' + $('<span>').text(sslQuery).html() + '&rdquo;';
		} else {
			count = 'Total: ' + total + ' domain' + (total !== 1 ? 's' : '') + '.';
		}
		$('#ssl-count').html(count);
		$('#ssl-pages').html(html);
	}
	/* the pages run over the rows the filter keeps (all of them when it is
	   empty); only the rows shown have their certificate read */
	function showSslPage(start) {
		sslStart = start;
		var n = 0;
		$('.ssl-row').each(function () {
			var match = sslQuery === '' || String($(this).attr('data-domain')).toLowerCase().indexOf(sslQuery) !== -1;
			if (match) n++;
			var on = match && n >= sslStart && n < sslStart + sslItems;
			$(this).toggle(on);
			if (on) loadSslRow(this);
		});
		renderSslFooter(n);
	}
	$('#ssl-search').on('input', function () {
		$('#ssl-search-clear').toggle($(this).val() !== '');
		sslQuery = $(this).val().toLowerCase().trim();
		showSslPage(1);
	});
	$('#ssl-search-clear').on('click', function () {
		$('#ssl-search').val('').trigger('input').focus();
	});
	$('#ssl-footer').on('click', '.page-link', function (e) {
		e.preventDefault();
		if ($(this).closest('.page-item').hasClass('disabled')) return;
		showSslPage(parseInt($(this).data('start'), 10));
	});
	showSslPage(1);

	$(document).on('click', '.ssl-replace', function (e) {
		e.preventDefault();
		sslReplace($(this).closest('tr').attr('data-domain'));
	});
	function sslReplace(domain) {
		if (!$('#domain option').filter(function () { return this.value === domain; }).length)
			$('<option>').val(domain).text(domain).appendTo('#domain');
		$('#existing, #replace, #certerror, #le-check, #le-method, #le-run').hide();
		bootstrap.Modal.getOrCreateInstance(document.getElementById('modal-add-ssl')).show();
		$('#domain').val(domain).trigger('change');
	}

	/* Let's Encrypt checks the domain through this server (it must point here),
	   or through a TXT record at the DNS provider (DNS-01: certbot-new in the
	   background, its output followed here) */
	var leOk = null, leSeq = 0, leFor = '', lePlan = null, leRun = '', leLocked = $(), leDone = false;
	/* once certbot installed the certificate there is nothing left to submit: only Close */
	function leFooter(done) {
		leDone = !!done;
		$('#ssl-cancel, #submit-btn').toggle(!leDone);
		$('#ssl-close').toggle(leDone);
	}
	$('#modal-add-ssl').on('show.bs.modal', function (e) { if (e.target === this) leFooter(false); });
	$('input[name=ssltype]').on('change', function () { if (leDone) leFooter(false); });
	var leDnsLabel = <?=json_encode($le_dns_label);?>;
	function leMethod() { return $('input[name=le-method]:checked').val() === 'dns' ? 'dns' : 'http'; }
	function leSubmit() {
		$('#submit-btn').prop('disabled', !!leRun || ($('#ssltype1').prop('checked') && leOk !== true));
	}
	function leCheck() {
		var domain = $('#domain').val(), method = leMethod(), seq = ++leSeq;
		leOk = null;
		lePlan = null;
		leFor = domain + '|' + method;
		leSubmit();
		if (!domain) return;
		var $c = $('#le-check').show().empty().removeClass('alert alert-danger text-success')
			.append('<span class="spinner-border spinner-border-sm me-2"></span>')
			.append(document.createTextNode(method === 'dns' ? 'Checking that ' + leDnsLabel + ' holds the zone of ' + domain + '…'
			                                                 : 'Checking that ' + domain + ' points to this server…'));
		if (method === 'dns') {
			$.post('./ajax-ssl/', { action: 'ajax-ssl-certbot', op: 'new-plan', domain: domain, method: 'dns' }, null, 'json').done(function (r) {
				if (seq !== leSeq) return;
				var d = r && r.ok ? r.data : null;
				$c.empty();
				if (!d) {
					leOk = false;
					$c.addClass('alert alert-danger').text(r && r.error ? r.error : 'The check failed.');
				} else if (!d.can) {
					leOk = false;
					var it = d.items && d.items[domain];
					var why = d.errors.length ? d.errors.join(' ') : (it && it.notes.length ? it.notes.join(' ') : 'It cannot be checked through DNS.');
					$c.addClass('alert alert-danger').append('<strong>Let\'s Encrypt can\'t issue it this way:</strong> ').append(document.createTextNode(why));
				} else {
					leOk = true;
					lePlan = d;
					$c.addClass('text-success').text('✓ Let\'s Encrypt will check ' + d.names.join(', ') + ' through ' + leDnsLabel + '.');
					$.each(d.left || {}, function (n, why) {
						$('<div class="text-muted small mt-1">').text('Left out: ' + n + '. ' + why).appendTo($c);
					});
					if (d.warnings && d.warnings.length)
						$('<div class="text-danger small mt-1">').text('Note: ' + d.warnings.join(' ')).appendTo($c);
				}
				leSubmit();
			}).fail(function () {
				if (seq !== leSeq) return;
				leOk = false;
				$c.empty().addClass('alert alert-danger').text('The check failed.');
				leSubmit();
			});
			return;
		}
		$.post('./ajax-ssl/', { action: 'ajax-ssl-certbot', op: 'points', domain: domain }, null, 'json').done(function (r) {
			if (seq !== leSeq) return;
			var d = r && r.ok ? r.data : null;
			$c.empty();
			if (!d) {
				leOk = false;
				$c.addClass('alert alert-danger').text(r && r.error ? r.error : 'The check failed.');
			} else if (d.free) {
				leOk = false;
				$c.addClass('alert alert-danger').text(d.free);
			} else if (d.here) {
				leOk = true;
				$c.addClass('text-success').text('✓ ' + domain + ' points to this server, so Let\'s Encrypt can issue the certificate.');
			} else {
				leOk = false;
				$c.addClass('alert alert-danger').append('<strong>Let\'s Encrypt can\'t issue it yet:</strong> ').append(document.createTextNode(d.note));
				if (leDnsLabel)
					$c.append(document.createTextNode(' Or choose DNS (DNS-01) above: it works before the domain points here.'));
			}
			leSubmit();
		}).fail(function () {
			if (seq !== leSeq) return;
			leOk = false;
			$c.empty().addClass('alert alert-danger').text('The check failed.');
			leSubmit();
		});
	}

	$("#ssltype2").on("focus change", function(value) {
		$("#uploadcert").show();
		$('#le-check, #le-method').hide();
		leSubmit();
	});
	$("#ssltype1").on("focus change", function(value) {
		$("#uploadcert").hide();
		$("#certerror").hide();
		$('#le-method').show();
		leEnsure();
	});
	$('input[name=le-method]').on('change', function () {
		leFooter(false);
		$('#le-run').hide();
		leCheck();
	});
	function leEnsure() {	// check once per domain and method; the answer is shown again when Let's Encrypt is chosen again
		if (leFor !== $('#domain').val() + '|' + leMethod()) leCheck();
		else { $('#le-check').show(); leSubmit(); }
	}
	function leResult(ok, msg) {
		$('#le-result').empty().append($('<div class="alert mb-0">').addClass(ok ? 'alert-success' : 'alert-danger').text(msg));
	}
	function leUnlock() {
		leLocked.prop('disabled', false);
		leLocked = $();
	}
	/* DNS-01: start certbot-new in the background, then show its lines as they come */
	function leNew() {
		var domain = $('#domain').val();
		$('#submit-btn').prop('disabled', true);
		$('#le-result').empty();
		certbotAsk(domain, 'new', { method: 'dns', names: lePlan.names }).done(function (r) {
			if (domain !== $('#domain').val()) return;
			if (!r || !r.ok) {
				$('#le-run').show();
				$('#le-run-title, #le-elapsed').text('');
				$('#le-out').hide();
				leResult(false, r && r.error ? r.error : 'certbot could not be started.');
				leSubmit();
				return;
			}
			leFollow(domain, r.data.run);
		}).fail(function () {
			$('#le-run').show();
			$('#le-out').hide();
			leResult(false, 'certbot could not be started.');
			leSubmit();
		});
	}
	function leFollow(domain, run) {
		leRun = run;
		leLocked = $('#domain, #choosecert input').filter(':not(:disabled)').prop('disabled', true);
		$('#le-check').hide();
		$('#le-run').show();
		$('#le-out').show().text('');
		$('#le-result').empty();
		$('#le-run-title').empty().append('<span class="spinner-border spinner-border-sm me-2"></span>')
			.append(document.createTextNode('certbot is working… (waiting for the TXT record can take a few minutes)'));
		leSubmit();
		var offset = 0, t0 = Date.now(), gone = 0;
		var tick = function () {
			if (leRun !== run) return;
			certbotAsk(domain, 'output', { run: run, offset: offset, 'new': 1 }).done(function (r) {
				if (leRun !== run) return;
				if (!r || !r.ok) return setTimeout(tick, 3000);
				var o = r.data;
				if (o.text) {
					var pre = document.getElementById('le-out');
					if (offset === 0) pre.textContent = '';
					pre.appendChild(document.createTextNode(o.text));
					pre.scrollTop = pre.scrollHeight;
				}
				offset = o.offset;
				var sec = Math.round((Date.now() - (o.started ? o.started * 1000 : t0)) / 1000);
				$('#le-elapsed').text(Math.floor(sec / 60) + ':' + ('0' + (sec % 60)).slice(-2));
				if (o.done || (!o.running && ++gone >= 2)) {
					leRun = '';
					leUnlock();
					var ok = !!(o.done && o.run && o.run.ok);
					$('#le-run-title').text("certbot's output");
					if (!$('#le-out').text()) $('#le-out').text('(nothing)');
					leResult(ok, o.done && o.run ? o.run.message : 'certbot stopped without a result. See: journalctl -u reqad-certbot-' + domain);
					if (ok) {	// done: the row now shows the new certificate and its Details
						leOk = false;
						leFor = '';
						leFooter(true);
					}
					leSubmit();
					cbReloadRow(domain);
					return;
				}
				setTimeout(tick, 2000);
			}).fail(function () { setTimeout(tick, 3000); });
		};
		setTimeout(tick, 1000);
	}
	$("#domain").on("change", function(value) {
		var domain = $(this).val();
		leOk = null; leSeq++; leFor = ''; lePlan = null;
		leFooter(false);
		if (leRun) { leRun = ''; leUnlock(); }	// certbot goes on in the background; the row shows the outcome
		$('#le-check, #le-run').hide();
		$('#submit-btn').prop('disabled', false);
		if(domain!='') {
			jQuery.ajax({
				method: "POST",
				url: "./ajax-ssl/",
				data: { action: 'ajax-ssl', domain: domain }
			}).done(function( msg ) {
				if(msg.substr(0, 6) != 'Error:') {
					$("#certerror").hide();
					$('#certificate').html(msg);
					$('#existing').show();
					if(msg.substr(0,18)=='<!--self-signed-->') {
						$("#ssltype1").prop("checked", true);
						$("#ssltype1").prop("disabled", false);
						$("#ssltype1").focus();
						$('#le-method').show();
						leEnsure();
						$("#uploadcert").hide();
						$("#choosecert").show();
					} else {
						$("#ssltype1").prop("disabled", true);
						$("#ssltype2").prop("checked", true);
						$("#ssltype2").focus();
						$('#le-method').hide();
						$("#uploadcert").show();
						$("#choosecert").hide();
					}
					$('#replace').show();
				} else {
					$('#existing').hide();
					$('#replace').hide();
					$("#uploadcert").hide();
					$("#choosecert").hide();
					$("#certerror").show();
					$('#certerrormsg').html(msg);
				}
			});
		}
	});
	$("#newcert").on("change", function(value) {
		$("#certerror").hide();
		console.log('check certificate');
		var newcert = $(this).val().trim();
		var domain = $('#domain').val();
		if(newcert.substr(0,27) != '-----BEGIN CERTIFICATE-----') {
			$("#certerror").show();
			$('#certerrormsg').html('Certificate should start with -----BEGIN CERTIFICATE-----');
		} else {
			jQuery.ajax({
				method: "POST",
				url: "./ajax-ssl/",
				data: { action: 'ajax-ssl', domain: domain, newcert: newcert }
			}).done(function( msg ) {
				if(msg.substr(0, 6) != 'Error:') {
					console.log('++ certificate is ok');
					$('#newcert').css('border', '1px solid #2fb344');
					$('#newcert').css('background-color', '#efe');
					$('#newcert').css('background-image', 'url(/images/check.svg)');
					$('#newcert').css('background-position', "99% 8%");
					$('#newcert').css('background-repeat', "no-repeat");
					$('#newcert').scrollTop(0);
					$('#newcert').prop('readonly', true);
					$('#newcert').css('overflow', 'hidden');
					//$('#newcert').removeClass('is-invalid');
					//$('#newcert').addClass('was-validated');
				} else {
					console.log('-- certificate error');
					$('#newcert').addClass('is-invalid');
					$('#newcert').removeClass('was-validated');
					$("#certerror").show();
					$('#certerrormsg').html(msg);
				}
			});
		}
	});
	$("#update-ssl").submit(function(event) {
    	event.preventDefault();
   		event.stopPropagation();
		$("#certerror").hide();
		console.log('submit update certificate');
		var domain = $('#domain').val();
		var newcert = $('#newcert').val().trim();
		var privkey = $('#privkey').val().trim();
		if($("#ssltype1").prop("checked")==true && leOk !== true) {
			leSubmit();	// Let's Encrypt can't check the domain through this server (or still checking)
		} else if($("#ssltype1").prop("checked")==true && leMethod() === 'dns') {
			if (!leRun && lePlan) leNew();
		} else if($("#ssltype1").prop("checked")==true) {
			console.log('upgrade self to letsencrypt');
			$('#update-ssl').removeClass('is-invalid');
			$('#update-ssl').addClass('was-validated');

			$('#submit-btn').prop('disabled', true);
			$("#update-ssl").unbind('submit').submit();
		} else if(newcert.substr(0,27) != '-----BEGIN CERTIFICATE-----') {
			$("#certerror").show();
			$('#certerrormsg').html('Certificate should start with -----BEGIN CERTIFICATE-----');
		} else if(!/-----BEGIN (RSA |EC )?PRIVATE KEY-----/.test(privkey)) {
			$("#certerror").show();
			$('#certerrormsg').html('Private key should be in PEM form, without a passphrase (-----BEGIN PRIVATE KEY-----)');
		} else {
			jQuery.ajax({
				method: "POST",
				url: "./ajax-ssl/",
				data: { action: 'ajax-ssl', domain: domain, newcert: newcert, privkey: privkey }
			}).done(function( msg ) {
				if(msg.substr(0, 6) != 'Error:') {
					console.log('sent!');
					$('#privkey').css('border', '1px solid #2fb344');
					$('#privkey').css('background-color', '#efe');
					$('#privkey').css('background-image', 'url(/images/check.svg)');
					$('#privkey').css('background-position', "99% 8%");
					$('#privkey').css('background-repeat', "no-repeat");
					$('#privkey').scrollTop(0);
					$('#privkey').prop('readonly', true);
					$('#privkey').css('overflow', 'hidden');

					$('#update-ssl').removeClass('is-invalid');
					$('#update-ssl').addClass('was-validated');

					$('#submit-btn').prop('disabled', true);
					$("#update-ssl").unbind('submit').submit();
				} else {
					$("#certerror").show();
					$('#certerrormsg').html(msg);
				}
			});
		}
    });
	$('#loadkey').click(function(event) {
			var domain = $('#domain').val();
			console.log('Load existing private key for '+domain);
			jQuery.ajax({
				method: "POST",
				url: "./ajax-ssl/",
				data: { action: 'ajax-ssl-getkey', domain: domain }
			}).done(function( msg ) {
				if(msg.substr(0, 6) != 'Error:') {
					$('#privkey').html(msg);
				} else {
					$("#certerror").show();
					$('#certerrormsg').html(msg);
				}
			});
    });	
});
</script>
<?=plugin_filter('ssl.page', '')?>
</body>
</html>
