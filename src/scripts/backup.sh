#!/bin/bash
WHITE='\033[1;29m'
GREY='\033[1;30m'
GREEN='\033[0;32m'
RED='\033[0;31m'
NC='\033[0m' # No Color

USER=$1
shift 2>/dev/null

if [ "${USER}" == "" ]; then
   echo "Usage: $(basename $0) user [-w] [-m] [-d] [--stage-only DIR] [--db-max-mb N]"
   echo "                    [--scope nightly|manual] [--no-excludes] [--archive FILE]"
   echo "  -w website (files w/o mail, config, ssl, cron, meta, DNS zone)"
   echo "  -m email   (mail folder, exim/dovecot settings, email DNS records)"
   echo "  -d databases     (-f legacy alias for -w -m)"
   echo "  --stage-only DIR  build backup-<user>/ inside DIR and stop (no tarball,"
   echo "                    no cleanup) - used by backup_remote.sh, which tars the"
   echo "                    staged tree and the homedir straight into an ssh pipe"
   echo "  --db-max-mb N     do not dump databases larger than N MB; list them in"
   echo "                    databases/_streamed_separately.txt instead"
   echo "  --scope S         which exclusion rules apply: manual (default) or nightly"
   echo "                    (Backup page > Exclusions; see scripts/backup_excludes.sh)"
   echo "  --no-excludes     ignore the exclusion rules and .nobackup markers - a full"
   echo "                    copy; filesystems mounted in the home directory are still"
   echo "                    skipped unless that is switched off on the Exclusions tab"
   echo "  --archive FILE    write the archive there (root only, mode 0600, the staging"
   echo "                    tree beside it) instead of ~/backup/backup_<user>_<date>.tar.gz;"
   echo "                    exits 1 when it could not be made - reqad backup create --local"
   exit 0
fi

if [ "$(id -u ${USER} 2>/dev/null)" == "" ]; then
   echo "User does not exists"
   exit 0
fi

# ---- what to include -------------------------------------------------------
# -w website : homedir minus mail/, web/php config, ssl, cron, meta, DNS zone
# -m email   : homedir mail/ only, exim/dovecot settings, email DNS records
# -d database
# -f         : legacy alias = -w -m (full account files)
INCLUDE_WEB=0
INCLUDE_MAIL=0
INCLUDE_DB=0
STAGE_ONLY=''
DB_MAX_MB=0
SCOPE=manual
NO_EXCLUDES=''
ARCHIVE_TO=''
while [ $# -gt 0 ]; do
	case "${1}" in
		-w) INCLUDE_WEB=1 ;;
		-m) INCLUDE_MAIL=1 ;;
		-d) INCLUDE_DB=1 ;;
		-f) INCLUDE_WEB=1; INCLUDE_MAIL=1 ;;
		--stage-only) STAGE_ONLY="${2}"; shift ;;
		--db-max-mb)  DB_MAX_MB="${2}"; shift ;;
		--scope)      SCOPE="${2}"; shift ;;
		--no-excludes) NO_EXCLUDES='--no-excludes' ;;
		--archive)    ARCHIVE_TO="${2}"; shift ;;
	esac
	shift
done
[ "${SCOPE}" == nightly ] || SCOPE=manual
# default (no flag): website only, matching the previous "files only" default
if [ ${INCLUDE_WEB} -eq 0 ] && [ ${INCLUDE_MAIL} -eq 0 ] && [ ${INCLUDE_DB} -eq 0 ]; then
	INCLUDE_WEB=1
fi
# homedir is streamed when either the website or the mail bundle is selected
INCLUDE_HOME=0
if [ ${INCLUDE_WEB} -eq 1 ] || [ ${INCLUDE_MAIL} -eq 1 ]; then
	INCLUDE_HOME=1
fi

DATE=$(date +%Y-%m-%d_%H%M)
REQAD='/usr/local/reqad'
PHP='/usr/bin/php82'
# -list/-noheader force plain output regardless of the panel's ~/.sqliterc (box mode)
# stock EL sqlite (what install-el*.sh installs); -init /dev/null ignores
# ~/.sqliterc, whose ".mode box" EL8's 3.26 rejects and which would corrupt
# the plain output parsed here
SQLITE='/usr/bin/sqlite3 -init /dev/null -batch -noheader -list'
DB_FILE="${REQAD}/db/reqad.db"
MYSQL='sudo mysql --defaults-extra-file=/root/.my.cnf'
MYSQLDUMP='sudo /usr/bin/mysqldump --defaults-extra-file=/root/.my.cnf'
if [ -f '/usr/bin/mariadb-dump' ]; then
	MYSQLDUMP='sudo /usr/bin/mariadb-dump --defaults-extra-file=/root/.my.cnf'
fi

# one domain per account (unique constraint in the accounts table)
DOMAIN=$(${SQLITE} "${DB_FILE}" "SELECT domain FROM accounts WHERE user='${USER}'" 2>/dev/null)
DNS_PROVIDER=$(${SQLITE} "${DB_FILE}" "SELECT value FROM settings WHERE name='dns-provider'" 2>/dev/null)

echo "User: ${USER}"
echo "Domain: ${DOMAIN}"

# ---- staging tree: a single root 'backup-<user>/' --------------------------
# Built on the same filesystem as the final archive (not /tmp) so big DB dumps
# don't hit a small tmpfs. Some files land root-owned (sudo cp), so the final
# cleanup uses sudo.
if [ -n "${STAGE_ONLY}" ]; then
	# caller owns the directory and the cleanup (backup_remote.sh streams from it)
	mkdir -p "${STAGE_ONLY}"
	BUILD="${STAGE_ONLY}"
elif [ -n "${ARCHIVE_TO}" ]; then
	# the caller (reqad backup create --local) checked the folder; the staging
	# tree holds password hashes and dumps, so it is root's alone like the archive
	[ "$(id -u)" -eq 0 ] || { echo "--archive needs root"; exit 1; }
	[ -e "${ARCHIVE_TO}" ] && { echo "${ARCHIVE_TO} already exists"; exit 1; }
	BUILD=$(umask 077; mktemp -d "$(dirname "${ARCHIVE_TO}")/.build_${USER}_${DATE}.XXXXXX") \
		|| { echo "cannot make a staging folder in $(dirname "${ARCHIVE_TO}")"; exit 1; }
else
	mkdir -p ~/backup/
	BUILD=$(mktemp -d ~/backup/.build_${USER}_${DATE}.XXXXXX)
fi
ROOT="${BUILD}/backup-${USER}"
mkdir -p "${ROOT}"

# ---- exclusions (Backup page > Exclusions, scripts/backup_excludes.sh) ------
# excludes.txt at the archive root records everything left out, so restore.sh
# can say what is missing instead of reporting a complete restore.
EXCLUDES_HELPER="${REQAD}/scripts/backup_excludes.sh"
EXCLUDED_REC="${ROOT}/excludes.txt"
EXCLUDED_DBS=" "
if [ -z "${NO_EXCLUDES}" ] && [ -x "${EXCLUDES_HELPER}" ]; then
	EXCLUDED_DBS=" $(sudo "${EXCLUDES_HELPER}" dbs "${USER}" "${SCOPE}" 2>/dev/null | xargs) "
fi
record_excluded() {   # $1 kind  $2 what  $3 detail
	[ -s "${EXCLUDED_REC}" ] || echo "# Left out of this backup. kind<TAB>what<TAB>detail" > "${EXCLUDED_REC}"
	printf '%s\t%s\t%s\n' "$1" "$2" "$3" >> "${EXCLUDED_REC}"
}

# helper: dump the DNS zone (or its email subset) if a provider is configured
dump_dns() {   # $1 = out file, $2 = extra flag (--email-only or empty)
	[ -z "${DOMAIN}" ] && return
	[ -z "${DNS_PROVIDER}" ] && return
	[ "${DNS_PROVIDER}" == "none" ] && return
	mkdir -p "${ROOT}/dns"
	${PHP} ${REQAD}/scripts/dump_dns_zone.php --domain="${DOMAIN}" --out="$1" $2 >> ${REQAD}/log/backup.log 2>&1
}

# ===========================================================================
# Databases  (-d)
# ===========================================================================
if [ ${INCLUDE_DB} -eq 1 ]; then
	echo -e "\n${WHITE}──────────────────────────────────────────────────────────────${NC}"
	echo -e "${WHITE}Backup databases${NC}"
	echo -e "${WHITE}──────────────────────────────────────────────────────────────${NC}"

	echo -n "Databases: "
	# The account's databases: "<user>_%" by name, plus the ones assigned to it
	# on the Databases page (db_owners) -- minus any "<user>_" one assigned to a
	# different account there, since an assignment wins over the prefix.
	# Assigned names are re-checked against MySQL (the row can outlive the
	# database) and against the identifier charset before reaching SQL.
	OWNED_BY_OTHERS=" $(${SQLITE} "${DB_FILE}" "SELECT dbname FROM db_owners WHERE user<>'${USER}'" 2>/dev/null | xargs) "
	ASSIGNED=''
	for DB in $(${SQLITE} "${DB_FILE}" "SELECT dbname FROM db_owners WHERE user='${USER}'" 2>/dev/null); do
		[[ "${DB}" =~ ^[A-Za-z0-9_][A-Za-z0-9_-]{0,63}$ ]] || continue
		[ -n "$(${MYSQL} -Ns -e "SHOW DATABASES LIKE '${DB//_/\\_}'")" ] && ASSIGNED="${ASSIGNED} ${DB}"
	done
	DBS=''
	for DB in $(${MYSQL} -Ns -e "show databases like \"${USER}\_%\"") ${ASSIGNED}; do
		[[ "${OWNED_BY_OTHERS}" == *" ${DB} "* ]] && continue
		DBS="${DBS} ${DB}"
	done
	DBS="${DBS# }"
	if [ "${DBS}" == "" ]; then
		echo '-'
	else
		echo ${DBS} | xargs echo | sed 's/ /, /'
		mkdir -p "${ROOT}/databases"

		# per-database dump (data + schema, no CREATE DATABASE)
		for DB in ${DBS}; do
			# CREATE DATABASE (with the real charset/collation) — written for every
			# database, including one skipped by --db-max-mb below, so a restore can
			# always rebuild the empty database.
			read CS COL < <(${MYSQL} -Ns -e "SELECT DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='${DB}'")
			echo "CREATE DATABASE IF NOT EXISTS \`${DB}\` CHARACTER SET ${CS:-utf8mb4} COLLATE ${COL:-utf8mb4_general_ci};" >> "${ROOT}/databases/_create_databases.sql"

			# excluded on the Exclusions tab: like a --db-max-mb one, its CREATE
			# DATABASE and grants are kept, so a restore rebuilds it empty
			if [[ "${EXCLUDED_DBS}" == *" ${DB} "* ]]; then
				echo "Skip database ${DB} (excluded from ${SCOPE} backups)"
				EXCLUDED_DB_LIST="${EXCLUDED_DB_LIST} ${DB}"
				continue
			fi

			# --db-max-mb: a big database is left out of the staged tree so the
			# caller can stream its dump straight to the backup server instead of
			# spooling a multi-GB .sql on this disk first. Its CREATE DATABASE and
			# its grants are still written below, so a restore rebuilds the empty
			# database and only the data has to be piped back in.
			if [ "${DB_MAX_MB}" -gt 0 ]; then
				DB_MB=$(${MYSQL} -Ns -e "SELECT COALESCE(ROUND(SUM(data_length+index_length)/1048576),0) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB}'" 2>/dev/null)
				if [ -n "${DB_MB}" ] && [ "${DB_MB}" -ge "${DB_MAX_MB}" ]; then
					echo "Skip database ${DB} (${DB_MB} MB >= ${DB_MAX_MB} MB) - streamed separately"
					echo "${DB}" >> "${ROOT}/databases/_streamed_separately.txt"
					continue
				fi
			fi
			echo "Dump database ${DB}"
			${MYSQLDUMP} --opt --lock-tables=false --single-transaction "${DB}" > "${ROOT}/databases/${DB}.sql"
			if [ ! -s "${ROOT}/databases/${DB}.sql" ]; then
				echo "Warning: ${DB}.sql is empty."
			fi
		done

		# restore.sh re-creates the assignment from this list
		for DB in ${ASSIGNED}; do echo "${DB}"; done > "${ROOT}/databases/_assigned.txt"
		[ -s "${ROOT}/databases/_assigned.txt" ] || rm -f "${ROOT}/databases/_assigned.txt"

		# Grants scoped to THIS account's databases only (the old wp_/wc_ grep
		# leaked grants from other accounts). Find every grantee that holds a
		# privilege on a <user>_% or an assigned database and export its
		# CREATE USER + GRANTs. mysql.db holds an assigned name as given (foo_db)
		# or LIKE-escaped (foo\_db, phpMyAdmin), so it is matched both ways.
		DB_IN="''"   # never empty: IN () is a syntax error
		for DB in ${ASSIGNED}; do DB_IN="${DB_IN},'${DB}','${DB//_/\\\\_}'"; done
		: > "${ROOT}/databases/_grants.sql"
		${MYSQL} -Ns -e "SELECT DISTINCT User, Host FROM mysql.db WHERE Db LIKE '${USER}\_%' OR Db IN (${DB_IN})" | \
		while IFS=$'\t' read -r GU GH; do
			[ "${GU}" == "" ] && continue
			# the panel's own short-lived logins (account panel phpMyAdmin, imports)
			case "${GU}" in rqpma-*|rqimp-*) continue ;; esac
			echo "-- ${GU}@${GH}" >> "${ROOT}/databases/_grants.sql"
			${MYSQL} -Ns -e "SHOW CREATE USER '${GU}'@'${GH}'" 2>/dev/null | \
				sed 's/^CREATE USER /CREATE USER IF NOT EXISTS /; s/$/;/' >> "${ROOT}/databases/_grants.sql"
			${MYSQL} -Ns -e "SHOW GRANTS FOR '${GU}'@'${GH}'" 2>/dev/null | \
				sed 's/$/;/' >> "${ROOT}/databases/_grants.sql"
		done
		echo "FLUSH PRIVILEGES;" >> "${ROOT}/databases/_grants.sql"
	fi
fi

# ===========================================================================
# Website  (-w): homedir minus mail/, web/php config, ssl, cron, meta, DNS zone
# ===========================================================================
if [ ${INCLUDE_WEB} -eq 1 ]; then

	# ---- web / php config -------------------------------------------------
	mkdir -p "${ROOT}/config"
	[ -f "/etc/nginx/conf.d/${DOMAIN}.conf" ] && sudo cp -p "/etc/nginx/conf.d/${DOMAIN}.conf" "${ROOT}/config/nginx-${DOMAIN}.conf"
	[ -f "/etc/httpd/conf.d/${DOMAIN}.conf" ] && sudo cp -p "/etc/httpd/conf.d/${DOMAIN}.conf" "${ROOT}/config/httpd-${DOMAIN}.conf"
	[ -f "/etc/php-fpm.d/${DOMAIN}.conf" ]    && sudo cp -p "/etc/php-fpm.d/${DOMAIN}.conf"    "${ROOT}/config/php-fpm-${DOMAIN}.conf"
	# a site on another PHP version has its pool under that version's folder
	for P in /etc/opt/remi/php[0-9][0-9]/php-fpm.d/"${DOMAIN}".conf; do
		[ -f "${P}" ] || continue
		sudo cp -p "${P}" "${ROOT}/config/php-pool-${DOMAIN}.conf" && echo "${P}" > "${ROOT}/config/php-pool-${DOMAIN}.path"
		break
	done

	# ---- SSL certificates -------------------------------------------------
	mkdir -p "${ROOT}/ssl"
	# -n first: with no domain (a half-created account) the path is live/ itself,
	# and every other domain's certificate AND private key would be copied in
	if [ -n "${DOMAIN}" ] && [ -d "/etc/letsencrypt/live/${DOMAIN}" ]; then
		# -L dereferences the live/ symlinks so the real cert + key are captured
		sudo cp -rL "/etc/letsencrypt/live/${DOMAIN}" "${ROOT}/ssl/letsencrypt-${DOMAIN}"
	fi
	[ -f "/etc/ssl/certs/${DOMAIN}.crt" ] && sudo cp -p "/etc/ssl/certs/${DOMAIN}.crt" "${ROOT}/ssl/${DOMAIN}.crt"
	[ -f "/etc/ssl/certs/${DOMAIN}.key" ] && sudo cp -p "/etc/ssl/certs/${DOMAIN}.key" "${ROOT}/ssl/${DOMAIN}.key"

	# ---- addon domains and subdomains -------------------------------------
	# Their files are in the home folder; their own settings go to
	# addons/<domain>/: the vhost (front and backend), the PHP pool with the
	# path it came from (which says its PHP version) and the certificate.
	ADDONS=$(sudo grep -lE "^#[[:space:]]*Additional domain of account ${USER}[[:space:]].*adddomain" /etc/nginx/conf.d/*.conf /etc/httpd/conf.d/*.conf 2>/dev/null \
		| xargs -r -n1 basename | sed 's/\.conf$//' | sort -u)
	for AD in ${ADDONS}; do
		echo "${AD}" | grep -qE '^[a-z0-9.-]+$' || continue
		[ "${AD}" = "${DOMAIN}" ] && continue
		AO="${ROOT}/addons/${AD}"
		mkdir -p "${AO}"
		[ -f "/etc/nginx/conf.d/${AD}.conf" ] && sudo cp -p "/etc/nginx/conf.d/${AD}.conf" "${AO}/nginx.conf"
		[ -f "/etc/httpd/conf.d/${AD}.conf" ] && sudo cp -p "/etc/httpd/conf.d/${AD}.conf" "${AO}/httpd.conf"
		for P in /etc/php-fpm.d/"${AD}".conf /etc/opt/remi/php[0-9][0-9]/php-fpm.d/"${AD}".conf; do
			[ -f "${P}" ] || continue
			sudo cp -p "${P}" "${AO}/pool.conf" && echo "${P}" > "${AO}/pool.path"
			break
		done
		if [ -d "/etc/letsencrypt/live/${AD}" ]; then
			sudo cp -rL "/etc/letsencrypt/live/${AD}" "${AO}/letsencrypt"
		fi
		[ -f "/etc/ssl/certs/${AD}.crt" ] && sudo cp -p "/etc/ssl/certs/${AD}.crt" "${AO}/ssl.crt"
		[ -f "/etc/ssl/certs/${AD}.key" ] && sudo cp -p "/etc/ssl/certs/${AD}.key" "${AO}/ssl.key"
	done

	# ---- cron -------------------------------------------------------------
	# /var/spool/cron is 0700 root, so the test must run via sudo (reqad can't stat it)
	if sudo test -f "/var/spool/cron/${USER}"; then
		mkdir -p "${ROOT}/cron"
		sudo cp -p "/var/spool/cron/${USER}" "${ROOT}/cron/crontab"
	fi

	# ---- password protected directories -------------------------------------
	# One root-owned file per protected folder (app/functions/protect.php): the
	# folder, the name its prompt shows and the users' password hashes.
	# restore.sh hands them to `reqad protect import`.
	if sudo test -d "/var/lib/reqad/protect/${USER}"; then
		mkdir -p "${ROOT}/protect"
		sudo find "/var/lib/reqad/protect/${USER}" -maxdepth 1 -type f -name '[0-9a-f]*' -exec cp -p {} "${ROOT}/protect/" \;
		rmdir "${ROOT}/protect" 2>/dev/null   # none: no folder in the backup
	fi

	# ---- meta: identity + panel row needed to recreate the account on restore --
	# (the homedir + dovecot lines hardcode the original uid/gid, so restore must
	#  recreate the user with the same ids and the same password hash)
	mkdir -p "${ROOT}/meta"
	getent passwd "${USER}" > "${ROOT}/meta/passwd"
	getent group  "${USER}" > "${ROOT}/meta/group"
	sudo grep "^${USER}:" /etc/shadow > "${ROOT}/meta/shadow" 2>/dev/null
	${SQLITE} "${DB_FILE}" "SELECT id, user, domain, disk_quota, has_email, status, created_at, dkim_selector FROM accounts WHERE user='${USER}'" > "${ROOT}/meta/account.tsv" 2>/dev/null
	# the account's own exclusion rules ride along so a restored account keeps
	# them (the server-wide '*' rules belong to the server, not the account)
	${SQLITE} "${DB_FILE}" "SELECT 'INSERT OR IGNORE INTO backup_excludes (user,kind,pattern,scope,note,created) VALUES ('||quote(user)||','||quote(kind)||','||quote(pattern)||','||quote(scope)||','||quote(note)||','||created||');' FROM backup_excludes WHERE user='${USER}'" > "${ROOT}/meta/backup_excludes.sql" 2>/dev/null
	[ -s "${ROOT}/meta/backup_excludes.sql" ] || rm -f "${ROOT}/meta/backup_excludes.sql"
	# the app installer's list of the account's apps (Joomla, Drupal, Nextcloud):
	# their files and databases are in the backup anyway; restore.sh hands the
	# list to `reqad installer import`, so they keep their updates
	if [ -x "${REQAD}/bin/reqad" ]; then
		sudo "${REQAD}/bin/reqad" installer export "${USER}" > "${ROOT}/meta/app_installs.json" 2>/dev/null
		grep -q '"app"' "${ROOT}/meta/app_installs.json" 2>/dev/null || rm -f "${ROOT}/meta/app_installs.json"
	fi

	# ---- full DNS zone dump ----------------------------------------------
	dump_dns "${ROOT}/dns/zone.json"
fi

# ===========================================================================
# Email  (-m): mail folder (in homedir/), exim/dovecot settings, email DNS
# ===========================================================================
# One mail domain's settings into $2: exim files, DKIM keys, its userdomains
# line, its mailboxes' dovecot lines, domain filters, autoresponders. The main
# domain goes to email/, the account's other mail domains (addon sites with
# mail) to email/domains/<domain>/.
backup_mail_domain() {   # $1 = domain  $2 = output folder
	local D="$1" OUT="$2"
	mkdir -p "${OUT}"
	[ -f "/etc/exim/domains/${D}" ]  && sudo cp -p "/etc/exim/domains/${D}"  "${OUT}/exim-domain"
	[ -f "/etc/exim/forwards/${D}" ] && sudo cp -p "/etc/exim/forwards/${D}" "${OUT}/exim-forwards"
	if [ -f "/etc/exim/keys/${D}.private.key" ] || [ -f "/etc/exim/keys/${D}.public.key" ]; then
		mkdir -p "${OUT}/dkim"
		sudo cp -p /etc/exim/keys/${D}.private.key "${OUT}/dkim/" 2>/dev/null
		sudo cp -p /etc/exim/keys/${D}.public.key  "${OUT}/dkim/" 2>/dev/null
	fi
	sudo grep "^${D}:" /etc/exim/userdomains > "${OUT}/userdomains-entry" 2>/dev/null
	# its mail handled by another provider (Mail provider on 2083)
	sudo grep -qxF "${D}" /etc/exim/remotedomains 2>/dev/null && echo "${D}" > "${OUT}/remote-mail"
	# NOTE: the panel's `emails` table is NOT backed up. Since db/1032.sql it is
	# only a du -skm cache keyed by address (the mailbox inventory is
	# /etc/dovecot/users, captured below as email/dovecot-users), and restoring a
	# cache is meaningless — it re-measures itself on first use.
	# dovecot mailbox auth lines (passwd-style, hashed) for this domain — needed to
	# restore working mailboxes (maildirs themselves ride along in homedir/mail/)
	sudo grep "@${D}:" /etc/dovecot/users > "${OUT}/dovecot-users" 2>/dev/null

	# ---- email filters: domain tier ---------------------------------------
	# Per-account Sieve needs no code here. Home IS the maildir root, so a
	# mailbox's ~/sieve/ and ~/.dovecot.sieve ride along inside homedir/mail/.
	# The global tier is server-wide, not part of any one account, so it is
	# deliberately left out of an account backup.
	# Only the .sieve source is taken. The .svbin beside it records the path it
	# was compiled from, so a copied binary would be permanently stale — restore
	# recompiles instead.
	if sudo test -f "/var/lib/reqad/sieve/domains/${D}.sieve"; then
		sudo cp -p "/var/lib/reqad/sieve/domains/${D}.sieve" "${OUT}/sieve-domain.sieve"
	fi
	# The rows that script was rendered from. Dumped as ready-to-run INSERTs via
	# quote() so the JSON in conditions/actions survives verbatim, quotes and all.
	${SQLITE} "${DB_FILE}" "SELECT 'INSERT OR IGNORE INTO email_filters (scope,target,name,enabled,priority,match_type,conditions,actions,stop) VALUES ('||quote(scope)||','||quote(target)||','||quote(name)||','||enabled||','||priority||','||quote(match_type)||','||quote(conditions)||','||quote(actions)||','||stop||');' FROM email_filters WHERE scope='domain' AND target='${D}'" > "${OUT}/email_filters.sql" 2>/dev/null
	[ -s "${OUT}/email_filters.sql" ] || rm -f "${OUT}/email_filters.sql"

	# ---- autoresponders ---------------------------------------------------
	# The `autoresponders` table is the truth; the live artefact (a Pigeonhole
	# vacation script under /var/lib/reqad/sieve/autoresponders/, or the legacy
	# /etc/exim/autoreply file) is rendered FROM it. Backing up the rows rather
	# than the artefact lets restore pick whichever backend the target machine
	# actually runs — see autoresponder_backend() in modules/functions.php.
	${SQLITE} "${DB_FILE}" "SELECT 'INSERT OR IGNORE INTO autoresponders (user,domain,subject,message,date_from,date_to,created_at) VALUES ('||quote(user)||','||quote(domain)||','||quote(subject)||','||quote(message)||','||quote(date_from)||','||quote(date_to)||','||quote(created_at)||');' FROM autoresponders WHERE domain='${D}'" > "${OUT}/autoresponders.sql" 2>/dev/null
	# The formatted message (db 1057) as a separate UPDATE, for the row with the
	# same text only: a server without the column still restores the text.
	if [ "$(${SQLITE} "${DB_FILE}" "SELECT COUNT(*) FROM pragma_table_info('autoresponders') WHERE name='html'" 2>/dev/null)" = "1" ]; then
		${SQLITE} "${DB_FILE}" "SELECT 'UPDATE autoresponders SET html='||quote(html)||' WHERE user='||quote(user)||' AND domain='||quote(domain)||' AND message='||quote(message)||';' FROM autoresponders WHERE domain='${D}' AND html<>''" >> "${OUT}/autoresponders.sql" 2>/dev/null
	fi
	[ -s "${OUT}/autoresponders.sql" ] || rm -f "${OUT}/autoresponders.sql"
}

if [ ${INCLUDE_MAIL} -eq 1 ]; then
	backup_mail_domain "${DOMAIN}" "${ROOT}/email"
	for MD in $(sudo grep -E ":[[:space:]]*${USER}[[:space:]]*$" /etc/exim/userdomains 2>/dev/null | cut -d: -f1 | tr -d ' ' | grep -vxF "${DOMAIN}"); do
		echo "${MD}" | grep -qE '^[a-z0-9.-]+$' || continue
		backup_mail_domain "${MD}" "${ROOT}/email/domains/${MD}"
	done

	# ---- mailing lists ------------------------------------------------------
	# The lists of the account's mail domains as one tar made by the list
	# engine (settings, members, sender lists, held messages, archive);
	# restore.sh hands it to `reqad mailing-list import`. Written through
	# standard output so the file is this user's, like the rest of the tree.
	if [ -x "${REQAD}/bin/reqad" ] && sudo test -f /var/lib/reqad/mailing-lists/lists.db; then
		if sudo "${REQAD}/bin/reqad" mailing-list export "${USER}" > "${ROOT}/email/mailing-lists.tar" 2>"${BUILD}/.ml-export.err"; then
			[ -s "${ROOT}/email/mailing-lists.tar" ] && echo "mailing lists: $(cat "${BUILD}/.ml-export.err")"
		else
			echo "Warning: the mailing lists were not backed up: $(cat "${BUILD}/.ml-export.err")"
		fi
		[ -s "${ROOT}/email/mailing-lists.tar" ] || rm -f "${ROOT}/email/mailing-lists.tar"
		rm -f "${BUILD}/.ml-export.err"
	fi

	# ---- email DNS records (MX / SPF / DKIM / DMARC) ----------------------
	dump_dns "${ROOT}/dns/dns-email.json" --email-only
fi

# ===========================================================================
# What the homedir tar leaves out — written for BOTH the local tarball below and
# backup_remote.sh, which reads ${BUILD}/.tar-excludes + .tar-flags after a
# --stage-only run. Outside ${ROOT}, so they are not part of the archive.
# ===========================================================================
: > "${BUILD}/.tar-excludes"; : > "${BUILD}/.tar-flags"
if [ ${INCLUDE_HOME} -eq 1 ] && [ -x "${EXCLUDES_HELPER}" ]; then
	sudo "${EXCLUDES_HELPER}" build "${USER}" "${SCOPE}" "${BUILD}" "${EXCLUDED_REC}" ${NO_EXCLUDES}
	sudo chown "$(id -u):$(id -g)" "${BUILD}/.tar-excludes" "${BUILD}/.tar-flags" 2>/dev/null
	[ -f "${EXCLUDED_REC}" ] && sudo chown "$(id -u):$(id -g)" "${EXCLUDED_REC}"
fi
for DB in ${EXCLUDED_DB_LIST}; do
	record_excluded db "${DB}" "${SCOPE} exclusion - restored empty"
done
if [ -s "${EXCLUDED_REC}" ]; then
	echo "Excluded from this backup:"
	grep -v '^#' "${EXCLUDED_REC}" | sed 's/^/  /'
fi

# ===========================================================================
# summary.txt — web stack + versions (best effort)
# ===========================================================================
{
	echo "Reqad backup summary"
	echo "===================="
	echo "User:    ${USER}"
	echo "Domain:  ${DOMAIN}"
	echo "Date:    $(date '+%Y-%m-%d %H:%M:%S %z')"
	echo "Host:    $(hostname)"
	INC=""
	[ ${INCLUDE_WEB} -eq 1 ]  && INC="website"
	[ ${INCLUDE_MAIL} -eq 1 ] && INC="${INC:+${INC}, }email"
	[ ${INCLUDE_DB} -eq 1 ]   && INC="${INC:+${INC}, }databases"
	echo "Bundles: ${INC}"
	echo "DNS provider: ${DNS_PROVIDER:-none}"
	echo
	if [ -f "/etc/nginx/conf.d/${DOMAIN}.conf" ]; then
		echo "Web stack: nginx + php-fpm"
	elif [ -f "/etc/httpd/conf.d/${DOMAIN}.conf" ]; then
		grep -q 'proxy:unix:' "/etc/httpd/conf.d/${DOMAIN}.conf" && echo "Web stack: apache + php-fpm" || echo "Web stack: apache (mod_php)"
	else
		echo "Web stack: unknown (no vhost found for ${DOMAIN})"
	fi
	[ -f "/etc/php-fpm.d/${DOMAIN}.conf" ] && echo "PHP pool:  /etc/php-fpm.d/${DOMAIN}.conf"
	echo
	echo "Versions:"
	echo "  nginx:   $(nginx -v 2>&1)"
	echo "  apache:  $(httpd -v 2>&1 | head -1)"
	echo "  db:      $(mysql --version 2>&1)"
	echo "  php:     $(php -v 2>&1 | head -1)"
	echo "  php (available): $(ls -d /opt/remi/php*/ 2>/dev/null | sed 's#/opt/remi/##;s#/##' | xargs echo) (system: $(rpm -q --qf '%{VERSION}' php-fpm 2>/dev/null))"
	echo
	if [ ${INCLUDE_HOME} -eq 1 ]; then
		echo -n "Homedir usage: "
		sudo du -skhx "/home/${USER}" 2>/dev/null | awk '{print $1}'
	fi
	if [ -s "${EXCLUDED_REC}" ]; then
		echo "Excluded: $(grep -vc '^#' "${EXCLUDED_REC}") item(s), listed in excludes.txt"
	fi
	if [ ${INCLUDE_DB} -eq 1 ] && [ "${DBS}" != "" ]; then
		echo "Databases: $(echo ${DBS} | xargs echo | sed 's/ /, /g')"
	fi
	if [ ${INCLUDE_WEB} -eq 1 ] || [ ${INCLUDE_MAIL} -eq 1 ]; then
		echo
		echo "SECURITY: this backup contains system and/or email account password"
		echo "hashes (meta/shadow, email/dovecot-users, databases/_grants.sql), like a"
		echo "cPanel cpmove. Treat the downloaded tarball as sensitive."
	fi
} > "${ROOT}/summary.txt" 2>/dev/null

# --stage-only: the staged tree IS the deliverable. No tarball, no cleanup -
# backup_remote.sh tars ${ROOT} and /home/<user> together into an ssh pipe and
# removes the directory itself afterwards.
if [ -n "${STAGE_ONLY}" ]; then
	echo "Staged ${ROOT}"
	exit 0
fi

# ===========================================================================
# Create the archive — a SINGLE root folder 'backup-<user>/'
# ===========================================================================
ARCHIVE=~/backup/backup_${USER}_${DATE}.tar.gz
[ -n "${ARCHIVE_TO}" ] && ARCHIVE="${ARCHIVE_TO}"
# tar writes a .part file, renamed only when tar did not fail: a full disk or a
# read error must not leave a half archive under the name restores look for.
# tar exit 1 = a file changed while it was read (normal on a live server).
ARCHIVE_PART="$(dirname "${ARCHIVE}")/.$(basename "${ARCHIVE}").part"
ARCHIVE_RC=0
finish_archive() {   # $1 = tar's exit code
	if [ "$1" -gt 1 ]; then
		sudo rm -f "${ARCHIVE_PART}"
		echo "FAILED: tar exit $1, no archive was written"
		ARCHIVE_RC=1
		return
	fi
	if [ -n "${ARCHIVE_TO}" ]; then
		chmod 600 "${ARCHIVE_PART}"
	else
		sudo chown reqad:reqad "${ARCHIVE_PART}"
	fi
	mv -f "${ARCHIVE_PART}" "${ARCHIVE}"
	echo "Done!"
	echo "Archive: ${ARCHIVE}"
}
if [ ${INCLUDE_HOME} -eq 1 ]; then
	echo -e "\n${WHITE}──────────────────────────────────────────────────────────────${NC}"
	echo -e "${WHITE}Backup homedir files${NC}"
	echo -e "${WHITE}──────────────────────────────────────────────────────────────${NC}"
	echo -n "Disk usage: "
	sudo du -skhx "/home/${USER}"
	echo -n "Creating archive $(basename ${ARCHIVE}) "

	# /home/<user> is streamed straight into backup-<user>/homedir/ via --transform
	# (no temp copy). The transform is anchored on ^<user> so it only rewrites the
	# /home members, not the already-prefixed backup-<user>/... members; 'S'/'H'
	# flags keep symlink/hardlink targets untouched.
	#   website+email  → full homedir
	#   website only   → homedir excluding mail/
	#   email only     → only mail/  (into homedir/mail/)
	# --anchored comes FIRST: it applies to the excludes after it, and every one
	# of them is "<user>/..." - unanchored, "<user>/mail" also dropped e.g.
	# public_html/<user>/mail, and a rule could reach the staged tree.
	mapfile -t TAR_FLAGS < <(grep -xE -- '--exclude-tag=\.nobackup|--exclude-caches' "${BUILD}/.tar-flags" 2>/dev/null)
	EXCLUDES=( --anchored --exclude-from="${BUILD}/.tar-excludes" "${TAR_FLAGS[@]}" )
	TRANSFORMS=( --transform "s,^${USER}/,backup-${USER}/homedir/,SH" --transform "s,^${USER}\$,backup-${USER}/homedir,SH" )
	HOMESRC=( -C /home "${USER}" )
	if [ ${INCLUDE_WEB} -eq 1 ] && [ ${INCLUDE_MAIL} -eq 0 ]; then
		EXCLUDES+=( --exclude "${USER}/mail" )
	elif [ ${INCLUDE_WEB} -eq 0 ] && [ ${INCLUDE_MAIL} -eq 1 ]; then
		TRANSFORMS=( --transform "s,^${USER}/mail/,backup-${USER}/homedir/mail/,SH" --transform "s,^${USER}/mail\$,backup-${USER}/homedir/mail,SH" )
		HOMESRC=( -C /home "${USER}/mail" )
	fi

	( umask 077; sudo tar czf "${ARCHIVE_PART}" "${EXCLUDES[@]}" "${TRANSFORMS[@]}" \
		-C "${BUILD}" "backup-${USER}" \
		"${HOMESRC[@]}" )
	finish_archive $?
else
	# no homedir (e.g. databases-only) — archive just the staged tree
	echo -n "Creating archive $(basename ${ARCHIVE}) "
	( umask 077; sudo tar czf "${ARCHIVE_PART}" -C "${BUILD}" "backup-${USER}" )
	finish_archive $?
fi

# cleanup (staging tree contains root-owned files from sudo cp)
sudo rm -rf "${BUILD}"
exit ${ARCHIVE_RC}
